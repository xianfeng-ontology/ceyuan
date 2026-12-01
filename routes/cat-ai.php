<?php
/* 🤖 AI 分类挂载助手（老路 2026-08-15：AI 员工干的活 AI 干——扫描未挂载 → AI 分析推荐 → 人工确认挂载）
   GET  /api/cat/unmapped?entity=xx   未挂载列表
   POST /api/cat/recommend            AI 分析推荐（{entity, ids[]} → 每物料推荐分类+置信度+理由）
   POST /api/cat/apply               人工确认挂载（{entity, id, category}）
   GET  /api/cat/entities            可 AI 挂载的实体清单 */
error_reporting(E_ALL & ~E_DEPRECATED);
$user = $_SESSION['portal_user'] ?? null;
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
$pdo = Database::pdo();

$ENTITIES = [
    'prod_master' => ['label' => '产品', 'root' => 'ITEM_PRD'],
    'raw_master' => ['label' => '原料', 'root' => 'ITEM_RAW'],
    'pkg_master' => ['label' => '包材', 'root' => 'ITEM_PKG'],
    'wip_master' => ['label' => '内容物', 'root' => 'ITEM_WIP'],
    'cus_master' => ['label' => '客户', 'root' => 'EXT_CUS'],
    'sup_master' => ['label' => '供应商', 'root' => 'EXT_PARTNER'],
    'frm_master' => ['label' => '配方', 'root' => 'PRO_FRM'],
    'equ_master' => ['label' => '设备', 'root' => 'EQU'],
    'line_master' => ['label' => '产线', 'root' => 'LINE'],
    /* 知识文档域（kb_docs 独立表，非 generic_records）—— ② 知识文档挂载 */
    'kb_docs' => ['label' => '知识文档', 'root' => 'KB', 'src' => 'kb_docs'],
];

/* 取实体记录（generic_records 与 kb_docs 双源） */
function catFetchRows(PDO $pdo, string $ent, array $entMeta): array
{
    if (($entMeta['src'] ?? '') === 'kb_docs') {
        $rows = [];
        foreach ($pdo->query('SELECT id, dtype, source, title, content, resource_category FROM kb_docs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = [
                'id' => (int) $r['id'], 'code' => (string) ($r['source'] ?? ''),
                'name' => (string) ($r['title'] ?? ''),
                'desc' => mb_substr(trim((string) ($r['content'] ?? '')), 0, 80),
                'data' => $r, 'is_kb' => true,
            ];
        }
        return $rows;
    }
    $rows = [];
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=' . $pdo->quote($ent))->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $rows[] = [
            'id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''),
            'name' => (string) ($d['name'] ?? ''),
            'desc' => mb_substr(trim((string) ($d['short_name'] ?? '') . ' ' . (string) ($d['description'] ?? '') . ' ' . (string) ($d['supply_items'] ?? '') . ' ' . (string) ($d['rel_content'] ?? '')), 0, 80),
            'data' => $d, 'is_kb' => false,
        ];
    }
    return $rows;
}

/** 分类树（域内全部，含编码/名称/父链） */
function catTreeAll(PDO $pdo, string $root): array
{
    $rows = [];
    foreach ($pdo->query('SELECT category_code, category_name, parent_code FROM cat_category WHERE status="active"')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[$r['category_code']] = $r;
    }
    /* 名称链 */
    $chain = function (string $code) use ($rows): string {
        $n = []; $g = 0;
        while ($code !== '' && isset($rows[$code]) && $g++ < 8) { array_unshift($n, (string) $rows[$code]['category_name']); $code = (string) $rows[$code]['parent_code']; }
        return implode('>', $n);
    };
    /* 找 root 子树 */
    $tree = [];
    $walk = function (string $code) use (&$walk, $rows, $chain): ?array {
        if (!isset($rows[$code])) { return null; }
        $kids = [];
        foreach ($rows as $c => $r) {
            if ((string) ($r['parent_code'] ?? '') === $code) { $k = $walk($c); if ($k) { $kids[] = $k; } }
        }
        return ['code' => $code, 'name' => (string) $rows[$code]['category_name'], 'path' => $chain($code), 'children' => $kids];
    };
    $rootNode = $walk($root);
    $flat = [];
    $flatten = function (array $node) use (&$flatten, &$flat): void {
        if (($node['code'] ?? '') !== '' && $node['code'] !== null) { $flat[] = $node['code'] . '|' . $node['path']; }
        foreach (($node['children'] ?? []) as $c) { $flatten($c); }
    };
    if ($rootNode) { $flatten($rootNode); }
    return $flat;
}

/* ── 未挂载列表 ── */
if ($method === 'GET' && $path === '/api/cat/unmapped') {
    $ent = (string) ($_GET['entity'] ?? 'prod_master');
    if (!isset($ENTITIES[$ent])) { echo json_encode(['ok' => false, 'msg' => '实体不支持']); exit; }
    $limit = max(1, min(200, (int) ($_GET['limit'] ?? 50)));
    $rows = [];
    foreach (catFetchRows($pdo, $ent, $ENTITIES[$ent]) as $m) {
        if (!empty($m['data']['resource_category'])) { continue; }
        if ($m['name'] === '' && $m['code'] === '') { continue; }
        $rows[] = ['id' => $m['id'], 'code' => $m['code'], 'name' => $m['name'], 'desc' => $m['desc']];
    }
    echo json_encode(['ok' => true, 'entity' => $ent, 'label' => $ENTITIES[$ent]['label'], 'total' => count($rows), 'rows' => array_slice($rows, 0, $limit)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── AI 分析推荐（批量，一次分析 ≤8 个物料）── */
if ($method === 'POST' && $path === '/api/cat/recommend') {
    $ent = (string) ($in['entity'] ?? 'prod_master');
    $ids = array_map('intval', (array) ($in['ids'] ?? []));
    if (!isset($ENTITIES[$ent]) || !$ids) { echo json_encode(['ok' => false, 'msg' => '实体与物料 ID 必填']); exit; }
    /* 取物料 + 分类树 */
    $mats = [];
    $all = catFetchRows($pdo, $ent, $ENTITIES[$ent]);
    $byId = [];
    foreach ($all as $m) { $byId[$m['id']] = $m; }
    foreach ($ids as $iid) {
        if (!isset($byId[$iid])) { continue; }
        $m = $byId[$iid];
        if (!empty($m['data']['resource_category'])) { continue; }
        $mats[] = ['id' => $m['id'], 'code' => $m['code'], 'name' => $m['name'], 'desc' => $m['desc']];
    }
    if (!$mats) { echo json_encode(['ok' => false, 'msg' => '没有可分析的未挂载物料']); exit; }
    $tree = catTreeAll($pdo, $ENTITIES[$ent]['root']);
    /* AI 网关调用 */
    $cfgFile = __DIR__ . '/../config/engines.php';
    $engCfg = is_file($cfgFile) ? (require $cfgFile) : [];
    $ekey = (string) ($engCfg['secret'] ?? '');
    $gwBase = (string) ($engCfg['gateway_base'] ?? 'http://127.0.0.1/api/ai-gateway/v1');
    $listStr = '';
    foreach ($mats as $i => $m) { $listStr .= ($i + 1) . '. ' . $m['code'] . ' ' . $m['name'] . ($m['desc'] !== '' ? '（' . $m['desc'] . '）' : '') . "\n"; }
    $isKb = (($ENTITIES[$ent]['src'] ?? '') === 'kb_docs');
    /* 提示词库注入（可编辑=可学习自增长 · 老路 2026-08-18）；无配置回退代码默认；物料分类=cat_ai_classify(🔒locked) */
    require_once __DIR__ . '/../core/PromptService.php';
    $expert = $isKb ? '你是企业知识管理专家。请根据文档标题与内容摘要，从分类树中选择最合适的知识分类（只能选叶子分类编码）。'
        : PromptService::get(db(), 'cat_ai_classify',
            '你是食品行业物料分类专家。请为以下物料从分类树中选择最合适的分类（只能选叶子分类编码）。');
    $objName = $isKb ? '文档' : '物料';
    $prompt = $expert . "\n"
        . "分类树（编码|完整路径）：\n" . implode("\n", array_slice($tree, 0, 60)) . "\n\n"
        . ($isKb ? "文档清单：\n" : "物料清单：\n") . $listStr . "\n"
        . "对每个{$objName}返回一行 JSON：{\"id\":物料ID,\"category\":\"分类编码\",\"confidence\":0-1,\"reason\":\"理由\"}\n"
        . "整体返回 JSON 数组，不要其他文字。";
    $ch = curl_init($gwBase . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_TIMEOUT => 120,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-AI-Key: ' . $ekey],
        CURLOPT_POSTFIELDS => json_encode(['messages' => [['role' => 'user', 'content' => $prompt]], 'max_tokens' => 3000], JSON_UNESCAPED_UNICODE),
    ]);
    $resp = curl_exec($ch); $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code !== 200 || $resp === false) { echo json_encode(['ok' => false, 'msg' => 'AI 网关无响应（HTTP ' . $code . '）']); exit; }
    $j = json_decode((string) $resp, true);
    $content = (string) ($j['choices'][0]['message']['content'] ?? '');
    if ($content === '') { echo json_encode(['ok' => false, 'msg' => '模型无输出']); exit; }
    /* 解析 AI 返回（可能是 ```json 包裹） */
    $content = preg_replace('/```json\s*|\s*```/', '', $content);
    $aiRows = json_decode($content, true);
    if (!is_array($aiRows)) { echo json_encode(['ok' => false, 'msg' => 'AI 返回解析失败：' . mb_substr($content, 0, 120)]); exit; }
    /* 校验分类编码存在，拼名称链 */
    $catNames = [];
    foreach ($pdo->query('SELECT category_code, category_name, parent_code FROM cat_category')->fetchAll(PDO::FETCH_ASSOC) as $cr) { $catNames[$cr['category_code']] = $cr; }
    $chain = function (string $code) use ($catNames): string {
        $n = []; $g = 0;
        while ($code !== '' && isset($catNames[$code]) && $g++ < 8) { array_unshift($n, (string) $catNames[$code]['category_name']); $code = (string) $catNames[$code]['parent_code']; }
        return implode('>', $n);
    };
    $recs = [];
    foreach ($aiRows as $r) {
        $key = (string) ($r['id'] ?? '');
        $cat = (string) ($r['category'] ?? '');
        if ($key === '' || !isset($catNames[$cat])) { continue; }
        /* AI 可能返回数字 id 或物料编码（实测返回编码）——两者都匹配 */
        $iid = 0;
        if (ctype_digit($key)) { $iid = (int) $key; }
        if ($iid <= 0) {
            foreach ($mats as $m) { if ((string) ($m['code'] ?? '') === $key) { $iid = (int) $m['id']; break; } }
        }
        if ($iid <= 0) { continue; }
        $recs[] = ['id' => $iid, 'category' => $cat, 'path' => $chain($cat), 'confidence' => (float) ($r['confidence'] ?? 0.5), 'reason' => (string) ($r['reason'] ?? '')];
    }
    echo json_encode(['ok' => true, 'entity' => $ent, 'recommendations' => $recs], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 人工确认挂载 ── */
if ($method === 'POST' && $path === '/api/cat/apply') {
    $ent = (string) ($in['entity'] ?? '');
    $iid = (int) ($in['id'] ?? 0);
    $cat = trim((string) ($in['category'] ?? ''));
    if ($ent === '' || $iid <= 0 || $cat === '') { echo json_encode(['ok' => false, 'msg' => '实体/ID/分类必填']); exit; }
    if (!isset($ENTITIES[$ent])) { echo json_encode(['ok' => false, 'msg' => '实体不支持']); exit; }
    $who = (string) ($user['username'] ?? 'admin');
    $at = date('Y-m-d H:i:s');
    $label = '#' . $iid;
    if (($ENTITIES[$ent]['src'] ?? '') === 'kb_docs') {
        /* 知识文档：写 kb_docs 表挂载字段 */
        $st = $pdo->prepare('SELECT title FROM kb_docs WHERE id=?');
        $st->execute([$iid]);
        $t = $st->fetchColumn();
        if ($t === false) { echo json_encode(['ok' => false, 'msg' => '文档不存在']); exit; }
        $label = (string) $t;
        $pdo->prepare('UPDATE kb_docs SET resource_category=?, category_confirmed_by=?, category_confirmed_at=? WHERE id=?')
            ->execute([$cat, $who, $at, $iid]);
    } else {
        $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE entity=? AND id=?');
        $st->execute([$ent, $iid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { echo json_encode(['ok' => false, 'msg' => '记录不存在']); exit; }
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $label = (string) ($d['code'] ?? ('#' . $iid));
        $d['resource_category'] = $cat;
        $d['category_confirmed_by'] = $who;
        $d['category_confirmed_at'] = $at;
        $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $iid]);
    }
    echo json_encode(['ok' => true, 'msg' => '已挂载：' . $label . ' → ' . $cat]);
    exit;
}

/* ── 可 AI 挂载实体清单 ── */
if ($method === 'GET' && $path === '/api/cat/entities') {
    $out = [];
    foreach ($ENTITIES as $k => $v) { $out[] = ['entity' => $k, 'label' => $v['label'], 'root' => $v['root']]; }
    echo json_encode(['ok' => true, 'rows' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}
