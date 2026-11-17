<?php
/** ⚖️ 单位换算服务 API（老路 2026-08-15：第二批⑥——SAP 单位换算体系，影响 MRP/配方数量计算）
 * 换算系数：1 fromunit = conversionfactor × tounit（如 1kg=0.001t、1箱=12瓶）
 * GET  /api/unit/list      换算规则列表（含反向派生标记）
 * GET  /api/unit/units     全部单位去重
 * POST /api/unit/convert   单位换算（直接 / 反向 / 链式中间单位，BFS 最多 2 跳）
 * POST /api/unit/create    快速新增规则（工作台内联，重复拦截） */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
/* 登录页/桌面页不拦截（否则 GET /login 被 401，登录页出不来） */
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
$pdo = Database::pdo();
$who = is_array($user) ? (string) ($user['username'] ?? 'admin') : (string) $user;

/** 读取全部启用换算规则：[[from,to,factor],...] */
function unitRules(): array {
    global $pdo;
    $rules = [];
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'unit_conversion\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d['status'] ?? '') === '停用') continue;
        $frm = (string) ($d['fromunit'] ?? ''); $to = (string) ($d['tounit'] ?? '');
        $factor = (float) ($d['conversionfactor'] ?? 0);
        if ($frm === '' || $to === '' || $factor <= 0 || $frm === $to) continue;
        $rules[] = [$frm, $to, $factor];
    }
    return $rules;
}

/** BFS 找 from→to 换算路径与总因子（最多 2 跳），找不到返回 null */
function unitPath(array $rules, string $from, string $to): ?array {
    if ($from === $to) return ['path' => [$from, $to], 'factor' => 1.0];
    /* 邻接表：unit → [ [other, factor] ]（方向：other = unit × factor） */
    $adj = [];
    foreach ($rules as [$frm, $to2, $factor]) {
        $adj[$frm][] = [$to2, $factor];
        $adj[$to2][] = [$frm, 1.0 / $factor];
    }
    /* BFS 最多 2 跳 */
    $queue = [[$from, 1.0, [$from]]];
    $seen = [$from => true];
    while ($queue) {
        [$u, $f, $path] = array_shift($queue);
        if (count($path) > 3) continue;
        foreach ($adj[$u] ?? [] as [$v, $vf]) {
            if (isset($seen[$v])) continue;
            $nf = $f * $vf;
            $np = array_merge($path, [$v]);
            if ($v === $to) return ['path' => $np, 'factor' => $nf];
            $seen[$v] = true;
            $queue[] = [$v, $nf, $np];
        }
    }
    return null;
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$method = $_SERVER['REQUEST_METHOD'];

/* ── 换算规则列表 ── */
if ($method === 'GET' && $path === '/api/unit/list') {
    $rows = [];
    $rules = unitRules();
    foreach ($rules as [$frm, $to, $factor]) {
        /* 反向路径（to→from）= 1/factor */
        $rev = unitPath($rules, $to, $frm);
        $revFactor = $rev ? $rev['factor'] : null;
        $rows[] = [
            'fromunit' => $frm, 'tounit' => $to, 'conversionfactor' => $factor,
            'reverse' => $revFactor !== null ? round($revFactor, 6) : null,
            'reverse_steps' => $rev ? count($rev['path']) - 1 : 0,
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 全部单位去重 ── */
if ($method === 'GET' && $path === '/api/unit/units') {
    $units = [];
    foreach (unitRules() as [$frm, $to]) {
        $units[$frm] = true; $units[$to] = true;
    }
    echo json_encode(['ok' => true, 'units' => array_keys($units)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 单位换算（直接/反向/链式）── */
/* 🔐 T08（2026-10-27）：执行台写接口角色闸——原实现只判登录不判人（任何登录用户可开单过账） */
if (isset($user) && (($method ?? 'GET') === 'POST')) {
    require_once __DIR__ . '/../core/RouteGuard.php';
    RouteGuard::requireAny($user, ['developer','rd_admin','pp_admin','mm_admin'], '单位主数据');
}

if ($method === 'POST' && $path === '/api/unit/convert') {
    $from = trim((string) ($in['from'] ?? ''));
    $to = trim((string) ($in['to'] ?? ''));
    $qty = (float) ($in['quantity'] ?? 0);
    if ($from === '' || $to === '') { echo json_encode(['ok' => false, 'msg' => '源单位与目标单位必填']); exit; }
    if ($qty < 0) { echo json_encode(['ok' => false, 'msg' => '数量不能为负']); exit; }
    $rules = unitRules();
    $p = unitPath($rules, $from, $to);
    if (!$p) {
        echo json_encode(['ok' => false, 'msg' => '未定义 ' . $from . ' → ' . $to . ' 的换算关系，请先在单位换算主数据维护（或经中间单位可达）']); exit;
    }
    $result = round($qty * $p['factor'], 6);
    $steps = count($p['path']) - 1;
    echo json_encode(['ok' => true, 'from' => $from, 'to' => $to, 'quantity' => $qty,
        'result' => $result, 'factor' => round($p['factor'], 6), 'steps' => $steps,
        'path' => implode(' → ', $p['path']),
        'msg' => $qty . ' ' . $from . ' = ' . $result . ' ' . $to . ($steps > 1 ? '（链式 ' . implode(' → ', $p['path']) . '）' : '')], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 快速新增规则 ── */
if ($method === 'POST' && $path === '/api/unit/create') {
    $from = trim((string) ($in['fromunit'] ?? ''));
    $to = trim((string) ($in['tounit'] ?? ''));
    $factor = (float) ($in['conversionfactor'] ?? 0);
    $remark = trim((string) ($in['remark'] ?? ''));
    if ($from === '' || $to === '' || $factor <= 0) { echo json_encode(['ok' => false, 'msg' => '源单位/目标单位/换算系数（>0）必填']); exit; }
    if ($from === $to) { echo json_encode(['ok' => false, 'msg' => '源单位与目标单位不能相同']); exit; }
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'unit_conversion\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d['fromunit'] ?? '') === $from && (string) ($d['tounit'] ?? '') === $to) {
            echo json_encode(['ok' => false, 'msg' => '换算规则 ' . $from . '→' . $to . ' 已存在']); exit;
        }
        if ((string) ($d['fromunit'] ?? '') === $to && (string) ($d['tounit'] ?? '') === $from) {
            echo json_encode(['ok' => false, 'msg' => '反向规则 ' . $to . '→' . $from . ' 已存在（反向自动推导，无需重复维护）']); exit;
        }
    }
    $code = $from . '-' . $to;
    $d = [
        'code' => $code, 'name' => $from . ' → ' . $to,
        'fromunit' => $from, 'tounit' => $to, 'conversionfactor' => (string) $factor,
        'remark' => $remark, 'status' => '启用',
        'createdbyuser' => $who, 'creationdate' => date('Y-m-d'),
    ];
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (\'unit_conversion\',?,?,?)')
        ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $who, date('Y-m-d H:i:s')]);
    echo json_encode(['ok' => true, 'fromunit' => $from, 'tounit' => $to, 'conversionfactor' => (string) $factor,
        'msg' => '换算规则已新增：1 ' . $from . ' = ' . $factor . ' ' . $to], JSON_UNESCAPED_UNICODE);
    exit;
}

/* 不匹配：静默返回，由 index.php 兜底 */
