<?php
/** 📋 盘点工作台 API（老路 2026-08-15：第二批⑤——盘点单→差异→盘盈亏凭证）
 * 链：建盘点单（账面数量从台账带出）→ 录入实盘 → 自动差异 → 过账（盘点盈/亏凭证 → 台账修正为实盘数）
 * SAP physical inventory 命名：physicalinventorydocument / bookquantity / countedquantity / differencequantity
 * POST /api/count/create  建盘点单（库位/物料 → 账面数量带出）
 * POST /api/count/enter   录入实盘数量（自动算差异）
 * POST /api/count/post    差异过账（盘点盈=入库+ / 盘点亏=出库−，台账修正为实盘数）
 * POST /api/count/cancel  取消（未过账）
 * GET  /api/count/list | detail | locations */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
require_once __DIR__ . '/../core/MaterialDocService.php';
$user = $_SESSION['portal_user'] ?? null;
/* 登录页/桌面页不拦截（否则 GET /login 被 401，登录页出不来） */
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
$pdo = Database::pdo();
$who = is_array($user) ? (string) ($user['username'] ?? 'admin') : (string) $user;

function ctAll(string $entity): array {
    global $pdo;
    $out = [];
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $d['_id'] = (int) $r['id'];
        $out[] = $d;
    }
    return $out;
}
function ctFind(string $entity, string $field, string $value): ?array {
    foreach (ctAll($entity) as $d) { if ((string) ($d[$field] ?? '') === $value) return $d; }
    return null;
}
function ctUpdate(int $id, array $d): void {
    global $pdo;
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
}
function ctInsert(string $entity, array $d, string $who): int {
    global $pdo;
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (?,?,?,?)')
        ->execute([$entity, json_encode($d, JSON_UNESCAPED_UNICODE), $who, date('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
}
/** 盘点单号：PIC-日期-3位流水（MAX 防重） */
function ctNo(): string {
    global $pdo;
    $pre = 'PIC-' . date('Ymd') . '-';
    $max = 0;
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'inventory_count\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $c = (string) ($d['physicalinventorydocument'] ?? '');
        if (strpos($c, $pre) === 0) $max = max($max, (int) substr($c, strlen($pre)));
    }
    return $pre . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
}
/** 库存台账镜像（物料/工厂/库位/批次/数量/单位/质检状态） */
function ctStockRows(): array {
    global $pdo;
    $out = [];
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'stock_master\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $out[] = [
            'material' => (string) ($d['material'] ?? ''),
            'plant' => (string) ($d['plant'] ?? ''),
            'storagelocation' => (string) ($d['storagelocation'] ?? ''),
            'batch' => (string) ($d['batch'] ?? ''),
            'qty' => (float) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? 0),
            'unit' => (string) ($d['materialbaseunit'] ?? 'kg'),
            'quality_status' => (string) ($d['quality_status'] ?? ''),
        ];
    }
    return $out;
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$method = $_SERVER['REQUEST_METHOD'];

/* ── 建盘点单（库位/物料 → 账面数量带出）── */
/* 🔐 T08（2026-10-27）：执行台写接口角色闸——原实现只判登录不判人（任何登录用户可开单过账） */
if (isset($user) && (($method ?? 'GET') === 'POST')) {
    require_once __DIR__ . '/../core/RouteGuard.php';
    RouteGuard::requireAny($user, ['mm_admin'], '盘点作业');
}

if ($method === 'POST' && $path === '/api/count/create') {
    $loc = trim((string) ($in['storagelocation'] ?? ''));
    $plant = trim((string) ($in['plant'] ?? ''));
    $type = (string) ($in['inventorycounttype'] ?? '周期性盘点');
    if ($loc === '') { echo json_encode(['ok' => false, 'msg' => '库存地点必填']); exit; }
    $reqMats = (array) ($in['materials'] ?? []); // 可选：指定物料列表；空=整库位盘点
    $rows = [];
    $i = 0;
    foreach (ctStockRows() as $s) {
        if ($s['storagelocation'] !== $loc) continue;
        if ($plant !== '' && $s['plant'] !== $plant) continue;
        if ($reqMats && !in_array($s['material'], $reqMats, true)) continue;
        if ($s['material'] === '') continue;
        $i++;
        $matName = '';
        foreach (['raw_master', 'pkg_master', 'wip_master', 'prod_master'] as $e) {
            foreach (ctAll($e) as $m) { if ((string) ($m['code'] ?? '') === $s['material']) { $matName = (string) ($m['name'] ?? ''); break 2; } }
        }
        $rows[] = [
            'item_no' => (string) $i, 'material' => $s['material'], 'materialname' => $matName,
            'bookquantity' => (string) round($s['qty'], 3), 'countedquantity' => '',
            'differencequantity' => '0', 'baseunit' => $s['unit'],
            'batch' => $s['batch'], 'storagelocation' => $s['storagelocation'], 'difference_status' => '',
        ];
    }
    if (!$rows) { echo json_encode(['ok' => false, 'msg' => '库位 ' . $loc . ' 无库存台账记录，无法盘点']); exit; }
    $no = ctNo();
    $d = [
        'code' => $no, 'name' => '盘点单 ' . $no . '（' . $loc . '）',
        'physicalinventorydocument' => $no, 'inventorycounttype' => $type,
        'plant' => $plant, 'storagelocation' => $loc,
        'countdate' => date('Y-m-d'), 'countingstatus' => '待盘点',
        'differencepostingstatus' => '未过账', 'materialdocument' => '',
        'status' => '待盘点', 'createdbyuser' => $who, 'creationdate' => date('Y-m-d'),
        '_subs' => ['items' => $rows],
    ];
    ctInsert('inventory_count', $d, $who);
    echo json_encode(['ok' => true, 'physicalinventorydocument' => $no, 'storagelocation' => $loc,
        'items' => count($rows), 'msg' => '盘点单 ' . $no . ' 已创建（' . count($rows) . ' 行账面数量已带出，待盘点）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 录入实盘数量（自动算差异）── */
if ($method === 'POST' && $path === '/api/count/enter') {
    $no = trim((string) ($in['physicalinventorydocument'] ?? ''));
    $items = (array) ($in['items'] ?? []);
    if ($no === '' || !$items) { echo json_encode(['ok' => false, 'msg' => '盘点单号与实盘明细必填']); exit; }
    $d = ctFind('inventory_count', 'physicalinventorydocument', $no);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '盘点单 ' . $no . ' 不存在']); exit; }
    $st = (string) ($d['countingstatus'] ?? '待盘点');
    if (in_array($st, ['已过账', '已取消'], true)) { echo json_encode(['ok' => false, 'msg' => '盘点单已' . $st . '，不可录入']); exit; }
    $rows = (array) ($d['_subs']['items'] ?? []);
    $errs = []; $diffCount = 0;
    foreach ($rows as &$r) {
        $itNo = (string) ($r['item_no'] ?? '');
        $val = null;
        foreach ($items as $o) { if ((string) ($o['item_no'] ?? '') === $itNo) { $val = $o['countedquantity']; break; } }
        if ($val === null) { $errs[] = '行 ' . $itNo . ' 未录入实盘数'; continue; }
        $book = (float) ($r['bookquantity'] ?? 0);
        $count = (float) $val;
        if ($count < 0) { $errs[] = '行 ' . $itNo . ' 实盘数不能为负'; continue; }
        $diff = round($count - $book, 3);
        $r['countedquantity'] = (string) round($count, 3);
        $r['differencequantity'] = (string) $diff;
        $r['difference_status'] = $diff > 0.0001 ? '盘盈' : ($diff < -0.0001 ? '盘亏' : '无差异');
        if ($diff !== 0.0) $diffCount++;
    }
    unset($r);
    if ($errs) { echo json_encode(['ok' => false, 'msg' => implode('；', $errs)]); exit; }
    $d['countingstatus'] = '已录入';
    $d['status'] = '已录入';
    $d['differencepostingstatus'] = '未过账';
    $d['_subs']['items'] = $rows;
    $d['updated_at'] = date('Y-m-d H:i:s');
    ctUpdate((int) $d['_id'], $d);
    echo json_encode(['ok' => true, 'physicalinventorydocument' => $no, 'countingstatus' => '已录入',
        'diff_lines' => $diffCount, 'msg' => '实盘已录入，差异行 ' . $diffCount . '（可过账盘盈亏）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 差异过账（盘点盈/亏凭证 → 台账修正为实盘数）── */
if ($method === 'POST' && $path === '/api/count/post') {
    $no = trim((string) ($in['physicalinventorydocument'] ?? ''));
    if ($no === '') { echo json_encode(['ok' => false, 'msg' => '盘点单号必填']); exit; }
    $d = ctFind('inventory_count', 'physicalinventorydocument', $no);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '盘点单 ' . $no . ' 不存在']); exit; }
    if ((string) ($d['differencepostingstatus'] ?? '') === '已过账') { echo json_encode(['ok' => false, 'msg' => '盘点单 ' . $no . ' 差异已过账，请勿重复']); exit; }
    if ((string) ($d['countingstatus'] ?? '') !== '已录入') { echo json_encode(['ok' => false, 'msg' => '尚未录入实盘数，无法过账（先录入）']); exit; }
    $rows = (array) ($d['_subs']['items'] ?? []);
    $items = [];
    foreach ($rows as $r) {
        $diff = (float) ($r['differencequantity'] ?? 0);
        if (abs($diff) < 0.0001) continue;
        $items[] = [
            'item_no' => (string) ($r['item_no'] ?? '1'), 'material' => (string) ($r['material'] ?? ''),
            'quantity' => (string) abs($diff), 'unit' => (string) ($r['baseunit'] ?? 'kg'),
            'plant' => (string) ($d['plant'] ?? ''), 'storagelocation' => (string) ($r['storagelocation'] ?? ($d['storagelocation'] ?? '')),
            'batch' => (string) ($r['batch'] ?? ''), 'goodsmovementtype' => $diff > 0 ? '盘点盈' : '盘点亏',
            'reference' => 'PIC:' . $no,
        ];
    }
    if (!$items) { echo json_encode(['ok' => false, 'msg' => '无差异行（实盘=账面），无需过账']); exit; }
    $ck = checkStock($pdo, $items);
    if (!$ck['ok']) { echo json_encode($ck); exit; }
    $r = postMaterialDoc($pdo, $who, 'PIC-POST-' . date('Ymd') . '-' . $no, '盘点调整', '盘点差异过账 ' . $no, $items, ['physicalinventorydocument' => $no]);
    if (!$r['ok']) { echo json_encode($r); exit; }
    $d['differencepostingstatus'] = '已过账';
    $d['countingstatus'] = '已过账';
    $d['status'] = '已过账';
    $d['materialdocument'] = (string) ($r['doc_id'] ?? '');
    $d['updated_at'] = date('Y-m-d H:i:s');
    ctUpdate((int) $d['_id'], $d);
    echo json_encode(['ok' => true, 'physicalinventorydocument' => $no, 'doc_id' => (int) ($r['doc_id'] ?? 0),
        'posted_lines' => (int) ($r['posted_lines'] ?? 0), 'msg' => '盘点差异已过账：' . $no . ' → 凭证 ' . (int) ($r['doc_id'] ?? 0) . '，台账已修正为实盘数'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 取消（未过账可取消）── */
if ($method === 'POST' && $path === '/api/count/cancel') {
    $no = trim((string) ($in['physicalinventorydocument'] ?? ''));
    $reason = trim((string) ($in['reason'] ?? ''));
    if ($no === '') { echo json_encode(['ok' => false, 'msg' => '盘点单号必填']); exit; }
    $d = ctFind('inventory_count', 'physicalinventorydocument', $no);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '盘点单 ' . $no . ' 不存在']); exit; }
    if ((string) ($d['differencepostingstatus'] ?? '') === '已过账') { echo json_encode(['ok' => false, 'msg' => '差异已过账不可取消（先冲销凭证）']); exit; }
    $d['countingstatus'] = '已取消';
    $d['status'] = '已取消';
    $d['cancellationreason'] = $reason ?: '人工取消';
    $d['updated_at'] = date('Y-m-d H:i:s');
    ctUpdate((int) $d['_id'], $d);
    echo json_encode(['ok' => true, 'physicalinventorydocument' => $no, 'msg' => '盘点单 ' . $no . ' 已取消'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 盘点单列表 ── */
if ($method === 'GET' && $path === '/api/count/list') {
    $rows = [];
    foreach (ctAll('inventory_count') as $d) {
        $its = (array) ($d['_subs']['items'] ?? []);
        $book = array_sum(array_map(fn($x) => (float) ($x['bookquantity'] ?? 0), $its));
        $diff = array_sum(array_map(fn($x) => (float) ($x['differencequantity'] ?? 0), $its));
        $first = $its[0] ?? [];
        $rows[] = [
            'id' => (int) ($d['_id'] ?? 0),
            'physicalinventorydocument' => (string) ($d['physicalinventorydocument'] ?? ''),
            'inventorycounttype' => (string) ($d['inventorycounttype'] ?? '周期性盘点'),
            'storagelocation' => (string) ($d['storagelocation'] ?? ''),
            'countdate' => (string) ($d['countdate'] ?? ''),
            'countingstatus' => (string) ($d['countingstatus'] ?? '待盘点'),
            'differencepostingstatus' => (string) ($d['differencepostingstatus'] ?? '未过账'),
            'materialdocument' => (string) ($d['materialdocument'] ?? ''),
            'items' => count($its),
            'book_total' => round($book, 3), 'diff_total' => round($diff, 3),
            'firstmaterial' => (string) ($first['material'] ?? ''),
            'firstmatname' => (string) ($first['materialname'] ?? ''),
        ];
    }
    usort($rows, fn($a, $b) => $b['id'] <=> $a['id']);
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 盘点单详情（含行项目账面/实盘/差异）── */
if ($method === 'GET' && $path === '/api/count/detail') {
    $no = trim((string) ($_GET['physicalinventorydocument'] ?? ''));
    if ($no === '') { echo json_encode(['ok' => false, 'msg' => '盘点单号必填']); exit; }
    $d = ctFind('inventory_count', 'physicalinventorydocument', $no);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '盘点单 ' . $no . ' 不存在']); exit; }
    echo json_encode(['ok' => true, 'physicalinventorydocument' => (string) ($d['physicalinventorydocument'] ?? $no),
        'inventorycounttype' => (string) ($d['inventorycounttype'] ?? ''), 'storagelocation' => (string) ($d['storagelocation'] ?? ''),
        'countdate' => (string) ($d['countdate'] ?? ''), 'countingstatus' => (string) ($d['countingstatus'] ?? ''),
        'differencepostingstatus' => (string) ($d['differencepostingstatus'] ?? ''),
        'materialdocument' => (string) ($d['materialdocument'] ?? ''),
        'items' => array_map(fn($x) => [
            'item_no' => (string) ($x['item_no'] ?? ''), 'material' => (string) ($x['material'] ?? ''),
            'materialname' => (string) ($x['materialname'] ?? ''), 'bookquantity' => (string) ($x['bookquantity'] ?? ''),
            'countedquantity' => (string) ($x['countedquantity'] ?? ''), 'differencequantity' => (string) ($x['differencequantity'] ?? ''),
            'difference_status' => (string) ($x['difference_status'] ?? ''), 'baseunit' => (string) ($x['baseunit'] ?? ''),
            'batch' => (string) ($x['batch'] ?? ''), 'storagelocation' => (string) ($x['storagelocation'] ?? ''),
        ], (array) ($d['_subs']['items'] ?? [])),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 库存地点列表（建单下拉）── */
if ($method === 'GET' && $path === '/api/count/locations') {
    $locs = [];
    foreach (ctStockRows() as $s) {
        $key = $s['storagelocation'];
        if ($key === '') continue;
        if (!isset($locs[$key])) $locs[$key] = ['storagelocation' => $key, 'plant' => $s['plant'], 'materials' => 0, 'qty' => 0.0];
        $locs[$key]['materials']++;
        $locs[$key]['qty'] += $s['qty'];
    }
    $rows = array_values($locs);
    usort($rows, fn($a, $b) => $b['materials'] <=> $a['materials']);
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* 不匹配：静默返回，由 index.php 兜底 */
