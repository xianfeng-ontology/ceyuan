<?php
/* ---------------- 策元 · 图谱/血缘/知识 只读引用 API（S5 · 2026-09-19 掘其用）
   ═══════════════════════════════════════════════════════════════════════════
   目的（老路 2026-09-19）：让鲜锋/智味把策元的**图谱 + 血缘 + 知识**当成
   「**API 外挂只读库**」自由引用 —— 补 S3 实测缺口（当时只有 /api/cat/ref/* 可跨引擎读，
   其余 12/13 被 session 闸拦）。

   范式：**照抄 /api/cat/ref/* 的成熟做法**（EngineAuth 签名双通道 + 纯只读 GET + 零写操作）。

   GET /api/graph/ref/board                 全链图数据（nodes + edges + by_class + timeline）
   GET /api/graph/ref/trace?type=&id=&depth= 单对象全链回溯（多跳 · 两表合查）
   GET /api/graph/ref/node?key=             单节点邻居（一跳，含关系与来源）
   GET /api/graph/ref/health                连通自检（供他引擎判断"外挂库通不通"）

   鉴权：EngineAuth 签名（或登录 session）；**纯只读，无任何写操作**（P0-5 prepared statement）
   ---------------- */

if ($method !== 'GET') { return; }   /* 只读通道仅 GET（非 GET 交回后续路由处理） */

/* 路径归一：/api/graph/ref/<子路径> */
if (strpos($path, '/api/graph/ref') !== 0) { return; }
$gPath = substr($path, strlen('/api/graph/ref'));
if ($gPath === '' || $gPath === false) { $gPath = '/'; }

/* ── 鉴权（照抄 cat_ref 双通道：登录 session 或引擎签名）── */
require_once __DIR__ . '/../core/EngineAuth.php';
$gRaw = file_get_contents('php://input') ?: '';
$gMe = function_exists('currentUser') ? currentUser() : null;
$gOk = (bool) $gMe;
if (!$gOk) {
    try { $gOk = EngineAuth::verify('GET', $path, $gRaw, getallheaders()); } catch (Throwable $e) { $gOk = false; }
}
if (!$gOk) {
    header('HTTP/1.1 401 Unauthorized');
    json_out(['ok' => false, 'error' => '签名验证失败']);
}

$pdo = Database::pdo();

/* ── ① 全链图数据（与页面 /api/lineage/board 同源，供他引擎直接绘自己的图）── */
if ($gPath === '/board') {
    require_once __DIR__ . '/../core/LineageEdgeService.php';
    $clsMap = LineageEdgeService::classOfRelations();
    $nodes = []; $edges = [];
    $addNode = function (string $t, string $id, string $name) use (&$nodes) {
        $key = $t . ($id !== '' ? ('#' . $id) : '');
        if ($key === '' || $key === '#') { return ''; }
        if (!isset($nodes[$key])) {
            $nodes[$key] = ['key' => $key, 'type' => $t, 'id' => $id, 'label' => ($name !== '' ? $name : $t), 'kind' => 'flow', 'hits' => 0];
        }
        $nodes[$key]['hits']++;
        return $key;
    };
    foreach ($pdo->query('SELECT engine,from_type,from_id,from_name,to_type,to_id,to_name,relation,operator,detail,created_at FROM data_lineage ORDER BY id LIMIT 500') as $r) {
        $f = $addNode((string) $r['from_type'], (string) $r['from_id'], (string) $r['from_name']);
        $t = $addNode((string) $r['to_type'], (string) $r['to_id'], (string) $r['to_name']);
        $edges[] = ['from' => $f, 'to' => $t, 'relation' => (string) $r['relation'],
            'class' => $clsMap[(string) $r['relation']] ?? 'structural', 'src' => 'flow',
            'note' => (string) $r['detail'], 'operator' => (string) $r['operator'],
            'engine' => (string) $r['engine'], 'at' => (string) $r['created_at']];
    }
    foreach ($pdo->query('SELECT from_entity,to_entity,relation_type,strength,source,note,created_at FROM meta_relation ORDER BY id LIMIT 500') as $r) {
        $f = $addNode((string) $r['from_entity'], '', '');
        $t = $addNode((string) $r['to_entity'], '', '');
        if (isset($nodes[$f])) { $nodes[$f]['kind'] = 'struct'; }
        if (isset($nodes[$t])) { $nodes[$t]['kind'] = 'struct'; }
        $edges[] = ['from' => $f, 'to' => $t, 'relation' => (string) $r['relation_type'],
            'class' => $clsMap[(string) $r['relation_type']] ?? 'structural', 'src' => 'struct',
            'note' => (string) $r['note'], 'operator' => (string) $r['source'],
            'engine' => 'ceyuan', 'at' => (string) $r['created_at'], 'strength' => (float) $r['strength']];
    }
    $byClass = [];
    foreach ($edges as $e) { $byClass[$e['class']][] = $e; }
    $cls = [];
    try {
        foreach ($pdo->query("SELECT code,label,weight FROM dict_meta WHERE dict_key='edge_class' AND enabled=1 ORDER BY sort") as $r) {
            $cls[] = ['code' => (string) $r['code'], 'label' => (string) $r['label'], 'weight' => (float) $r['weight']];
        }
    } catch (Throwable $e) { }
    json_out([
        'ok' => true, 'source' => 'ceyuan', 'api' => '/api/graph/ref/board',
        'nodes' => array_values($nodes), 'edges' => $edges, 'edges_by_class' => $byClass, 'classes' => $cls,
        'stats' => ['nodes' => count($nodes), 'edges' => count($edges),
            'flow' => count(array_filter($edges, fn($e) => $e['src'] === 'flow')),
            'struct' => count(array_filter($edges, fn($e) => $e['src'] === 'struct'))],
    ]);
}

/* ── ② 单对象全链回溯（多跳 · 两表合查 · 类型容错）── */
if ($gPath === '/trace') {
    $t = trim((string) ($_GET['type'] ?? ''));
    $i = trim((string) ($_GET['id'] ?? ''));
    $d = (int) ($_GET['depth'] ?? 3);
    if ($t === '') { json_out(['ok' => false, 'error' => '缺少 type']); }
    require_once __DIR__ . '/../app/Services/LineageService.php';
    $res = LineageService::traceByClass($t, $i, max(1, min(6, $d)));
    $res['source'] = 'ceyuan';
    json_out($res);
}

/* ── ③ 单节点一跳邻居（轻量 · 供他引擎做「悬停看关联」）── */
if ($gPath === '/node') {
    $k = trim((string) ($_GET['key'] ?? ''));
    if ($k === '') { json_out(['ok' => false, 'error' => '缺少 key']); }
    /* key 形如 material#RAW-001；拆成 type/id */
    $parts = explode('#', $k, 2);
    $type = $parts[0]; $id = $parts[1] ?? '';
    require_once __DIR__ . '/../app/Services/LineageService.php';
    $res = LineageService::trace($type, $id, 1);
    json_out(['ok' => true, 'source' => 'ceyuan', 'node' => $k,
        'upstream' => $res['upstream'], 'downstream' => $res['downstream'], 'edges' => $res['edges']]);
}

/* ── ④ 连通自检（他引擎判断「外挂库通不通」）── */
if ($gPath === '/health' || $gPath === '/') {
    $st = ['meta_relation' => 0, 'data_lineage' => 0, 'kb_entry' => 0, 'kb_lineage' => 0, 'cat_category' => 0, 'cat_field' => 0];
    foreach ($st as $t => $v) {
        try { $st[$t] = (int) $pdo->query("SELECT COUNT(*) FROM {$t}")->fetchColumn(); } catch (Throwable $e) { $st[$t] = -1; }
    }
    json_out(['ok' => true, 'source' => 'ceyuan', 'api' => '/api/graph/ref/health',
        'counts' => $st,
        'capabilities' => [
            'board' => ['ok' => true, 'desc' => '全链图数据（nodes+edges+by_class）'],
            'trace' => ['ok' => true, 'desc' => '单对象多跳全链回溯'],
            'node' => ['ok' => true, 'desc' => '单节点一跳邻居'],
        ],
        'note' => '策元图谱/血缘只读外挂库；纯只读 GET；鉴权＝EngineAuth 签名或登录会话',
        'checked_at' => date('Y-m-d H:i:s')]);
}

json_out(['ok' => false, 'error' => '未知子路径：' . $gPath,
    'available' => ['/api/graph/ref/board', '/api/graph/ref/trace', '/api/graph/ref/node', '/api/graph/ref/health']]);
