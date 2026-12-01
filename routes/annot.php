<?php
/* ============================================================
 * 数据标注 AI 员工（③ 老路 2026-08-15：AI 自动为本体和单据做类型/属性/特征/行为/风险/标签/类别标注）
 * 范式：AI 只出草案(pending) → 人工确认(confirmed)才生效 → 标注台账供 AI 问答注入（活知识图谱）
 * 一切皆可配置：标注维度在 annot_defs 表，可扩展
 *  GET  /api/annot/dimensions   标注维度清单
 *  GET  /api/annot/targets      可标注目标实体清单
 *  POST /api/annot/run          {target_type, ids[], annot_type} → AI 批量标注 → 生成 pending 草案
 *  GET  /api/annot/items        标注台账（status/annot_type/target_type 过滤）
 *  POST /api/annot/confirm      批量确认 {ids[]} → confirmed（生效）
 *  POST /api/annot/reject       批量驳回 {ids[]} → rejected
 * ============================================================ */
error_reporting(E_ALL & ~E_DEPRECATED);
@set_time_limit(150); /* AI 批量分析可能超过 PHP 默认 15s 执行上限 */
$user = $_SESSION['portal_user'] ?? null;
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
$pdo = Database::pdo();

/* 可标注目标实体（generic_records + kb_docs 双源） */
$TARGETS = [
    'prod_master' => '产品', 'raw_master' => '原料', 'pkg_master' => '包材', 'wip_master' => '内容物',
    'cus_master' => '客户', 'sup_master' => '供应商', 'frm_master' => '配方',
    'sales_order' => '销售订单', 'po_order' => '采购订单', 'pr_master' => '采购申请',
    'mat_doc' => '物料凭证', 'stock_master' => '库存台账', 'kb_docs' => '知识文档',
];

/** 取目标记录（统一双源） */
function annotFetch(PDO $pdo, string $targetType): array
{
    if ($targetType === 'kb_docs') {
        $rows = [];
        foreach ($pdo->query('SELECT id, title, content, resource_category FROM kb_docs ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[] = ['id' => (int) $r['id'], 'code' => '', 'name' => (string) $r['title'], 'desc' => mb_substr(trim((string) $r['content']), 0, 100)];
        }
        return $rows;
    }
    $rows = [];
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=' . $pdo->quote($targetType))->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        /* 素材：name/code + 全部标量业务字段（AI 分析依据越全越准） */
        $picks = [];
        foreach ($d as $k => $v) {
            if (!is_scalar($v) || $v === '' || $v === null || $v === []) { continue; }
            if ($k === 'code' || $k === 'name' || $k === 'resource_category' || $k === 'category_confirmed_by' || $k === 'category_confirmed_at') { continue; }
            $s = (string) $v;
            if (mb_strlen($s) > 40) { $s = mb_substr($s, 0, 40) . '…'; }
            $picks[] = $k . '=' . $s;
        }
        $rows[] = ['id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''), 'name' => (string) ($d['name'] ?? ($d['title'] ?? '')), 'desc' => mb_substr(implode(' ', $picks), 0, 200)];
    }
    return $rows;
}

/* ── 目标数据（页面加载目标清单用）── */
if ($method === 'GET' && $path === '/api/annot/targets-data') {
    $targetType = (string) ($_GET['target_type'] ?? 'raw_master');
    if (!isset($TARGETS[$targetType])) { echo json_encode(['ok' => false, 'msg' => '目标实体不支持']); exit; }
    $limit = max(1, min(200, (int) ($_GET['limit'] ?? 100)));
    $rows = array_slice(annotFetch($pdo, $targetType), 0, $limit);
    echo json_encode(['ok' => true, 'target_type' => $targetType, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 标注维度清单 ── */
if ($method === 'GET' && $path === '/api/annot/dimensions') {
    $rows = [];
    foreach ($pdo->query('SELECT annot_type, name, icon, targets, enabled FROM annot_defs WHERE enabled=1 ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = ['annot_type' => $r['annot_type'], 'name' => $r['name'], 'icon' => $r['icon']];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 目标实体清单 ── */
if ($method === 'GET' && $path === '/api/annot/targets') {
    $out = [];
    foreach ($TARGETS as $ent => $label) {
        $n = 0;
        if ($ent === 'kb_docs') { $n = (int) $pdo->query('SELECT COUNT(*) FROM kb_docs')->fetchColumn(); }
        else { $n = (int) $pdo->query('SELECT COUNT(*) FROM generic_records WHERE entity=' . $pdo->quote($ent))->fetchColumn(); }
        $out[] = ['target_type' => $ent, 'label' => $label, 'count' => $n];
    }
    echo json_encode(['ok' => true, 'rows' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── AI 批量标注（生成 pending 草案）── */
if ($method === 'POST' && $path === '/api/annot/run') {
    $targetType = (string) ($in['target_type'] ?? '');
    $ids = array_map('intval', (array) ($in['ids'] ?? []));
    $annotType = (string) ($in['annot_type'] ?? '');
    if (!isset($TARGETS[$targetType]) || !$ids || $annotType === '') { echo json_encode(['ok' => false, 'msg' => '目标实体/ID/标注维度必填']); exit; }
    $st = $pdo->prepare('SELECT prompt_template FROM annot_defs WHERE annot_type=? AND enabled=1');
    $st->execute([$annotType]);
    $tpl = (string) $st->fetchColumn();
    if ($tpl === '') { echo json_encode(['ok' => false, 'msg' => '标注维度不存在或未启用']); exit; }
    /* 取目标数据 */
    $all = annotFetch($pdo, $targetType);
    $byId = [];
    foreach ($all as $m) { $byId[$m['id']] = $m; }
    $targets = [];
    foreach ($ids as $iid) {
        if (!isset($byId[$iid])) { continue; }
        $m = $byId[$iid];
        $targets[] = ['id' => $m['id'], 'code' => $m['code'], 'name' => $m['name'], 'desc' => $m['desc']];
    }
    if (!$targets) { echo json_encode(['ok' => false, 'msg' => '没有可标注的目标']); exit; }
    $listStr = '';
    foreach ($targets as $i => $m) { $listStr .= ($i + 1) . '. #' . $m['id'] . ' ' . $m['code'] . ' ' . $m['name'] . ($m['desc'] !== '' ? '（' . $m['desc'] . '）' : '') . "\n"; }
    $prompt = $tpl . "\n\n目标数据：\n" . $listStr . "\n整体返回 JSON 数组（每项目标一个对象，含 id 与 items），不要其他文字。";
    /* AI 网关 */
    $cfgFile = __DIR__ . '/../config/engines.php';
    $engCfg = is_file($cfgFile) ? (require $cfgFile) : [];
    $ekey = (string) ($engCfg['secret'] ?? '');
    $gwBase = (string) ($engCfg['gateway_base'] ?? 'http://127.0.0.1/api/ai-gateway/v1');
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
    $content = preg_replace('/```json\s*|\s*```/', '', $content);
    $aiRows = json_decode($content, true);
    if (!is_array($aiRows)) { echo json_encode(['ok' => false, 'msg' => 'AI 返回解析失败：' . mb_substr($content, 0, 120)]); exit; }
    /* 落库 pending */
    $who = (string) ($user['username'] ?? 'admin');
    $at = date('Y-m-d H:i:s');
    $ins = $pdo->prepare('INSERT INTO annot_items (annot_type, target_type, target_id, target_label, key, value, confidence, reason, status, created_by, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
    $count = 0;
    foreach ($aiRows as $r) {
        $key = trim((string) ($r['id'] ?? ''), "# \t\n\r\0\x0B"); /* AI 可能返回 #2238 前缀 */
        $iid = 0;
        if (ctype_digit($key)) { $iid = (int) $key; }
        if ($iid <= 0) { foreach ($targets as $t) { if ((string) $t['code'] === $key) { $iid = (int) $t['id']; break; } } }
        if ($iid <= 0 || !isset($byId[$iid])) { continue; }
        foreach ((array) ($r['items'] ?? []) as $it) {
            $k = (string) ($it['key'] ?? $annotType);
            $v = (string) ($it['value'] ?? '');
            $conf = (float) ($it['confidence'] ?? 0.5);
            if ($v === '') { continue; }
            $ins->execute([$annotType, $targetType, $iid, (string) $byId[$iid]['name'], $k, $v, $conf, (string) ($it['reason'] ?? ''), 'pending', $who, $at]);
            $count++;
        }
    }
    echo json_encode(['ok' => true, 'annot_type' => $annotType, 'target_type' => $targetType, 'created' => $count, 'msg' => '数据标注师已生成 ' . $count . ' 条标注草案，请检查确认'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 标注台账 ── */
if ($method === 'GET' && $path === '/api/annot/items') {
    $status = (string) ($_GET['status'] ?? '');
    $annotType = (string) ($_GET['annot_type'] ?? '');
    $targetType = (string) ($_GET['target_type'] ?? '');
    $limit = max(1, min(300, (int) ($_GET['limit'] ?? 100)));
    $sql = 'SELECT * FROM annot_items WHERE 1=1';
    $args = [];
    if ($status !== '') { $sql .= ' AND status=?'; $args[] = $status; }
    if ($annotType !== '') { $sql .= ' AND annot_type=?'; $args[] = $annotType; }
    if ($targetType !== '') { $sql .= ' AND target_type=?'; $args[] = $targetType; }
    $sql .= ' ORDER BY id DESC LIMIT ' . $limit;
    $st = $pdo->prepare($sql); $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    /* 统计 */
    $stats = ['pending' => 0, 'confirmed' => 0, 'rejected' => 0];
    foreach ($pdo->query('SELECT status, COUNT(*) c FROM annot_items GROUP BY status') as $sr) { $stats[$sr['status']] = (int) $sr['c']; }
    echo json_encode(['ok' => true, 'rows' => $rows, 'stats' => $stats], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 批量确认（生效）── */
if ($method === 'POST' && $path === '/api/annot/confirm') {
    $ids = array_map('intval', (array) ($in['ids'] ?? []));
    if (!$ids) { echo json_encode(['ok' => false, 'msg' => '请选择要确认的标注']); exit; }
    $who = (string) ($user['username'] ?? 'admin');
    $at = date('Y-m-d H:i:s');
    $st = $pdo->prepare("UPDATE annot_items SET status='confirmed', confirmed_by=?, confirmed_at=? WHERE id=? AND status='pending'");
    $n = 0;
    foreach ($ids as $iid) { $st->execute([$who, $at, $iid]); $n += $st->rowCount(); }
    echo json_encode(['ok' => true, 'confirmed' => $n, 'msg' => '已确认 ' . $n . ' 条标注生效'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 批量驳回 ── */
if ($method === 'POST' && $path === '/api/annot/reject') {
    $ids = array_map('intval', (array) ($in['ids'] ?? []));
    if (!$ids) { echo json_encode(['ok' => false, 'msg' => '请选择要驳回的标注']); exit; }
    $who = (string) ($user['username'] ?? 'admin');
    $at = date('Y-m-d H:i:s');
    $st = $pdo->prepare("UPDATE annot_items SET status='rejected', confirmed_by=?, confirmed_at=? WHERE id=? AND status='pending'");
    $n = 0;
    foreach ($ids as $iid) { $st->execute([$who, $at, $iid]); $n += $st->rowCount(); }
    echo json_encode(['ok' => true, 'rejected' => $n, 'msg' => '已驳回 ' . $n . ' 条标注'], JSON_UNESCAPED_UNICODE);
    exit;
}
