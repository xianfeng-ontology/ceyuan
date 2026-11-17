<?php
/* ---------------- 数据血缘 + AI 督办 ---------------- */
/* 血缘记录（引擎签名调用 / 登录用户） */
if ($path === '/api/lineage/add' && $method === 'POST') {
    $me = currentUser();
    $authed = $me && isAdmin($me);
    if (!$authed) {
        $body = file_get_contents('php://input') ?: '';
        $authed = EngineAuth::verify($method, $path, $body, getallheaders()); // 引擎签名调用
    }
    if (!$authed) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '无权限']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(LineageService::add($raw));
}
/* 血缘查询（按对象查上下游） */
if ($path === '/api/lineage/query' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(LineageService::query((string) ($_GET['type'] ?? ''), (string) ($_GET['id'] ?? '')));
}
/* 最近血缘 */
if ($path === '/api/lineage/recent' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'lineage' => LineageService::recent()]);
}

/* 🕸 血缘复盘看板数据（S4-A · 2026-09-19 掘其用）
   口径：**以边表为主体**直接出图 —— 不从本体树节点出发（实测本体树节点 category_code 与
        边表节点 实体名/frm_master 等【命名空间完全不通】，故星图页点节点画不出链；
        本端点绕开该问题，直接把边表渲染成图；命名空间桥属 B 项，另议）。
   返回：nodes（去重节点）+ edges（两表合并）+ edges_by_class（按 edge_class 分组）+ timeline（按时间排序） */
if ($path === '/api/lineage/board' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $pdo = Database::pdo();
    require_once __DIR__ . '/../core/LineageEdgeService.php';
    require_once __DIR__ . '/../core/NamespaceBridge.php';
    $clsMap = LineageEdgeService::classOfRelations();
    /* 🔀 噪声过滤开关（B · 2026-09-19 老路裁：**不动数据，仅在展示/查询层过滤**）
       噪声 = 既非显式命名空间、也非 form_defs 实体、也非本体码的节点（如历史遗留 app_mat/materials）
       ⇒ 默认过滤；?noise=1 可查看（透明可查，不隐藏事实） */
    $showNoise = ((string) ($_GET['noise'] ?? '0')) === '1';

    $nodes = [];   /* node_key => [id,label,kind,hits] */
    $edges = [];
    $skip = [];    /* 被过滤的噪声节点 */
    $addNode = function (string $t, string $id, string $name) use (&$nodes, &$skip, $showNoise) {
        $key = $t . ($id !== '' ? ('#' . $id) : '');
        if ($key === '' || $key === '#') { return ''; }
        if (!$showNoise && NamespaceBridge::isNoise($t)) {
            $skip[$key] = ($skip[$key] ?? 0) + 1;
            return '';
        }
        if (!isset($nodes[$key])) {
            $ontCode = NamespaceBridge::toCode($t);   /* 🧬 本体码（B 桥 · 查不到留空不编造） */
            $nodes[$key] = ['key' => $key, 'type' => $t, 'id' => $id, 'label' => ($name !== '' ? $name : $t),
                'kind' => 'flow', 'hits' => 0, 'ontology_code' => $ontCode];
        }
        $nodes[$key]['hits']++;
        return $key;
    };

    /* ① data_lineage（数据流转边） */
    foreach ($pdo->query('SELECT engine,from_type,from_id,from_name,to_type,to_id,to_name,relation,operator,detail,created_at FROM data_lineage ORDER BY id LIMIT 500') as $r) {
        $f = $addNode((string) $r['from_type'], (string) $r['from_id'], (string) $r['from_name']);
        $t = $addNode((string) $r['to_type'], (string) $r['to_id'], (string) $r['to_name']);
        $edges[] = ['from' => $f, 'to' => $t, 'relation' => (string) $r['relation'],
            'class' => $clsMap[(string) $r['relation']] ?? 'structural', 'src' => 'flow',
            'note' => (string) $r['detail'], 'operator' => (string) $r['operator'],
            'engine' => (string) $r['engine'], 'at' => (string) $r['created_at']];
    }
    /* ② meta_relation（结构/行为边） */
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

    /* 按 edge_class 分组 + 时间轴（复盘用） */
    $byClass = [];
    foreach ($edges as $e) { $byClass[$e['class']][] = $e; }
    $timeline = $edges;
    usort($timeline, fn($a, $b) => strcmp((string) $b['at'], (string) $a['at']));

    /* edge_class 词表（前端图例用 · 一切皆可配置） */
    $classes = [];
    try {
        foreach ($pdo->query("SELECT code,label,weight FROM dict_meta WHERE dict_key='edge_class' AND enabled=1 ORDER BY sort") as $r) {
            $classes[] = ['code' => (string) $r['code'], 'label' => (string) $r['label'], 'weight' => (float) $r['weight']];
        }
    } catch (Throwable $e) { }

    json_out([
        'ok' => true,
        'nodes' => array_values($nodes),
        'edges' => $edges,
        'edges_by_class' => $byClass,
        'timeline' => array_slice($timeline, 0, 200),
        'classes' => $classes,
        'stats' => [
            'nodes' => count($nodes), 'edges' => count($edges),
            'flow' => count(array_filter($edges, fn($e) => $e['src'] === 'flow')),
            'struct' => count(array_filter($edges, fn($e) => $e['src'] === 'struct')),
            'noise_filtered' => count($skip),
            'bridge_nodes' => count(array_filter($nodes, fn($n) => ($n['ontology_code'] ?? '') !== '')),
        ],
        'bridge' => NamespaceBridge::stats(),   /* 🧬 桥健康度（表单覆盖率/边节点可桥率） */
        'note' => '以边表为主体直接出图；噪声节点（无真身）默认过滤，?noise=1 可查看',
    ]);
}
/* AI 督办扫描 */
if ($path === '/api/supervise/scan' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员']]);
    }
    $raw = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(SuperviseService::scan((int) ($raw['hours'] ?? 24)));
}
