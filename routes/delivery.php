<?php
/** 📦 交付单 API（老路 2026-08-15：第二批④——拣配→装运→过账，衔接销售发货后）
 * 链：销售订单 → 交付单（DL）→ 拣配 → 装运 → 过账发货 PGI（601 凭证扣台账）→ 开票
 * SAP LIKP（抬头）/ LIPS（行项目）命名
 * POST /api/delivery/create  销售订单 → 交付单（行项目带入）
 * POST /api/delivery/pick    拣配确认（数量≤交付量，部分/完全）
 * POST /api/delivery/ship    装运登记（装运点/承运商/车牌/装载时间）
 * POST /api/delivery/pgi     过账发货（601 凭证 → 台账− → 回写交付单+销售订单）
 * POST /api/delivery/cancel  取消（未过账可取消）
 * GET  /api/delivery/list | detail */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
require_once __DIR__ . '/../core/MaterialDocService.php';
$user = $_SESSION['portal_user'] ?? null;
/* 登录页/桌面页不拦截（否则 GET /login 被 401，登录页出不来） */
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
$pdo = Database::pdo();
$who = is_array($user) ? (string) ($user['username'] ?? 'admin') : (string) $user;

function dvAll(string $entity): array {
    global $pdo;
    $out = [];
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $d['_id'] = (int) $r['id'];
        $out[] = $d;
    }
    return $out;
}
function dvFind(string $entity, string $field, string $value): ?array {
    foreach (dvAll($entity) as $d) { if ((string) ($d[$field] ?? '') === $value) return $d; }
    return null;
}
function dvUpdate(int $id, array $d): void {
    global $pdo;
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
}
function dvInsert(string $entity, array $d, string $who): int {
    global $pdo;
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (?,?,?,?)')
        ->execute([$entity, json_encode($d, JSON_UNESCAPED_UNICODE), $who, date('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
}
/** 交付编号：DL-日期-3位流水（MAX 防重） */
function dvNo(): string {
    global $pdo;
    $pre = 'DL-' . date('Ymd') . '-';
    $max = 0;
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'delivery_order\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $c = (string) ($d['delivery'] ?? '');
        if (strpos($c, $pre) === 0) $max = max($max, (int) substr($c, strlen($pre)));
    }
    return $pre . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
}
/** 物料名称反查 */
function dvMatName(string $code): string {
    foreach (['raw_master', 'pkg_master', 'wip_master', 'prod_master'] as $e) {
        foreach (dvAll($e) as $m) {
            if ((string) ($m['code'] ?? '') === $code) return (string) ($m['name'] ?? '');
        }
    }
    return '';
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$method = $_SERVER['REQUEST_METHOD'];

/* ── 创建交付单（销售订单 → DL + LIPS 行项目）── */
/* 🔐 T08（2026-10-27）：执行台写接口角色闸——原实现只判登录不判人（任何登录用户可开单过账） */
if (isset($user) && (($method ?? 'GET') === 'POST')) {
    require_once __DIR__ . '/../core/RouteGuard.php';
    RouteGuard::requireAny($user, ['mm_admin','sales','sd_admin'], '发运/拣配');
}

if ($method === 'POST' && $path === '/api/delivery/create') {
    $so = trim((string) ($in['salesorder'] ?? ''));
    if ($so === '') { echo json_encode(['ok' => false, 'msg' => '销售订单号必填']); exit; }
    $od = dvFind('sales_order', 'salesorder', $so);
    if (!$od) { echo json_encode(['ok' => false, 'msg' => '销售订单 ' . $so . ' 不存在']); exit; }
    $st = (string) ($od['status'] ?? '新建');
    if (in_array($st, ['已关闭', '已退货'], true)) { echo json_encode(['ok' => false, 'msg' => '订单已' . $st . '，不能建交付单']); exit; }
    if (in_array($st, ['已发货'], true)) { echo json_encode(['ok' => false, 'msg' => '订单已发货，无需建交付单']); exit; }
    foreach (dvAll('delivery_order') as $dv) {
        if ((string) ($dv['salesorder'] ?? '') === $so && (string) ($dv['deliverystatus'] ?? '') !== '已取消') {
            echo json_encode(['ok' => false, 'msg' => '订单 ' . $so . ' 已有交付单 ' . (string) ($dv['delivery'] ?? '') . '，请勿重复建单'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    $items = (array) ($od['_subs']['items'] ?? []);
    if (!$items) { echo json_encode(['ok' => false, 'msg' => '销售订单无行项目，无法建交付单']); exit; }
    $inItems = (array) ($in['items'] ?? []); // 可选：覆盖交付数量
    $rows = [];
    $i = 0;
    foreach ($items as $it) {
        $i++;
        $mat = (string) ($it['material'] ?? '');
        if ($mat === '') continue;
        $qty = 0;
        foreach ($inItems as $o) { if ((string) ($o['item_no'] ?? '') === (string) ($it['item_no'] ?? '')) { $qty = (float) ($o['quantity'] ?? 0); break; } }
        if ($qty <= 0) { $qty = (float) ($it['quantity'] ?? 0); }
        $rows[] = [
            'item_no' => (string) ($it['item_no'] ?? (string) $i),
            'material' => $mat, 'materialname' => (string) ($it['materialname'] ?? dvMatName($mat)),
            'deliveryquantity' => (string) round($qty, 3), 'salesunit' => (string) ($it['salesunit'] ?? 'kg'),
            'pickedquantity' => '0', 'goodsissuequantity' => '0',
            'batch' => (string) ($it['batch'] ?? ''), 'storagelocation' => (string) ($it['storagelocation'] ?? ''),
        ];
    }
    if (!$rows) { echo json_encode(['ok' => false, 'msg' => '订单行项目为空，无法建交付单']); exit; }
    $no = dvNo();
    $dv = [
        'code' => $no, 'name' => '交付单 ' . $no . '（' . $so . '）',
        'delivery' => $no, 'deliverytype' => '标准交付',
        'salesorder' => $so, 'soldtoparty' => (string) ($od['soldtoparty'] ?? ''),
        'deliverydate' => (string) ($od['requesteddeliverydate'] ?? date('Y-m-d')),
        'plant' => (string) ($od['plant'] ?? ''), 'storagelocation' => (string) ($od['storagelocation'] ?? ''),
        'shippingpoint' => '', 'shippingtype' => '', 'carrier' => '', 'vehiclenumber' => '',
        'loadingdate' => '', 'loadingtime' => '',
        'deliverystatus' => '待拣配', 'pickingstatus' => '未拣配', 'goodsmovementstatus' => '未过账',
        'actualgoodsmovementdate' => '', 'materialdocument' => '',
        'deliveryblockreason' => '', 'status' => '待拣配',
        'createdbyuser' => $who, 'creationdate' => date('Y-m-d'),
        '_subs' => ['items' => $rows],
    ];
    $id = dvInsert('delivery_order', $dv, $who);
    echo json_encode(['ok' => true, 'delivery' => $no, 'salesorder' => $so, 'soldtoparty' => (string) ($od['soldtoparty'] ?? ''),
        'items' => count($rows), 'msg' => '交付单 ' . $no . ' 已创建（' . count($rows) . ' 行，待拣配）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 拣配确认（数量≤交付量，部分/完全）── */
if ($method === 'POST' && $path === '/api/delivery/pick') {
    $no = trim((string) ($in['delivery'] ?? ''));
    $items = (array) ($in['items'] ?? []);
    if ($no === '' || !$items) { echo json_encode(['ok' => false, 'msg' => '交付单号与拣配明细必填']); exit; }
    $dv = dvFind('delivery_order', 'delivery', $no);
    if (!$dv) { echo json_encode(['ok' => false, 'msg' => '交付单 ' . $no . ' 不存在']); exit; }
    $st = (string) ($dv['deliverystatus'] ?? '待拣配');
    if (in_array($st, ['已过账', '已取消'], true)) { echo json_encode(['ok' => false, 'msg' => '交付单已' . $st . '，不可拣配']); exit; }
    $rows = (array) ($dv['_subs']['items'] ?? []);
    $tot = 0; $picked = 0; $errs = [];
    foreach ($rows as &$r) {
        $itNo = (string) ($r['item_no'] ?? '');
        $qty = 0;
        foreach ($items as $o) { if ((string) ($o['item_no'] ?? '') === $itNo) { $qty = (float) ($o['pickedquantity'] ?? 0); break; } }
        $delQty = (float) ($r['deliveryquantity'] ?? 0);
        if ($qty < 0 || $qty > $delQty + 0.001) { $errs[] = '行 ' . $itNo . ' 拣配量 ' . $qty . ' 超出交付量 ' . $delQty; continue; }
        $r['pickedquantity'] = (string) round($qty, 3);
        $tot += $delQty; $picked += $qty;
    }
    unset($r);
    if ($errs) { echo json_encode(['ok' => false, 'msg' => implode('；', $errs)]); exit; }
    $all = $tot > 0 && $picked >= $tot - 0.001;
    $dv['pickingstatus'] = $all ? '已拣配' : ($picked > 0 ? '部分拣配' : '未拣配');
    if ($all && $st === '待拣配') { $dv['deliverystatus'] = '已拣配'; }
    $dv['_subs']['items'] = $rows;
    $dv['updated_at'] = date('Y-m-d H:i:s');
    dvUpdate((int) $dv['_id'], $dv);
    echo json_encode(['ok' => true, 'delivery' => $no, 'pickingstatus' => $dv['pickingstatus'],
        'picked' => round($picked, 3), 'total' => round($tot, 3),
        'msg' => '拣配完成：' . round($picked, 3) . ' / ' . round($tot, 3) . '（' . $dv['pickingstatus'] . '）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 装运登记 ── */
if ($method === 'POST' && $path === '/api/delivery/ship') {
    $no = trim((string) ($in['delivery'] ?? ''));
    if ($no === '') { echo json_encode(['ok' => false, 'msg' => '交付单号必填']); exit; }
    $dv = dvFind('delivery_order', 'delivery', $no);
    if (!$dv) { echo json_encode(['ok' => false, 'msg' => '交付单 ' . $no . ' 不存在']); exit; }
    $st = (string) ($dv['deliverystatus'] ?? '待拣配');
    if (in_array($st, ['已过账', '已取消'], true)) { echo json_encode(['ok' => false, 'msg' => '交付单已' . $st . '，不可装运']); exit; }
    if ((string) ($dv['pickingstatus'] ?? '') !== '已拣配') {
        echo json_encode(['ok' => false, 'msg' => '拣配未完成（当前 ' . (string) ($dv['pickingstatus'] ?? '未拣配') . '），需全量拣配后才能装运']); exit;
    }
    $dv['shippingpoint'] = (string) ($in['shippingpoint'] ?? $dv['shippingpoint'] ?? '');
    $dv['shippingtype'] = (string) ($in['shippingtype'] ?? $dv['shippingtype'] ?? '');
    $dv['carrier'] = (string) ($in['carrier'] ?? $dv['carrier'] ?? '');
    $dv['vehiclenumber'] = (string) ($in['vehiclenumber'] ?? $dv['vehiclenumber'] ?? '');
    $dv['loadingdate'] = (string) ($in['loadingdate'] ?? date('Y-m-d'));
    $dv['loadingtime'] = (string) ($in['loadingtime'] ?? date('H:i'));
    $dv['deliverystatus'] = '已装运';
    $dv['status'] = '已装运';
    $dv['updated_at'] = date('Y-m-d H:i:s');
    dvUpdate((int) $dv['_id'], $dv);
    echo json_encode(['ok' => true, 'delivery' => $no, 'deliverystatus' => '已装运',
        'msg' => '装运登记完成：' . $no . '（装运点 ' . $dv['shippingpoint'] . ' / 承运 ' . $dv['carrier'] . '）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 过账发货 PGI（601 凭证 → 台账− → 回写交付单+销售订单）── */
if ($method === 'POST' && $path === '/api/delivery/pgi') {
    $no = trim((string) ($in['delivery'] ?? ''));
    if ($no === '') { echo json_encode(['ok' => false, 'msg' => '交付单号必填']); exit; }
    $dv = dvFind('delivery_order', 'delivery', $no);
    if (!$dv) { echo json_encode(['ok' => false, 'msg' => '交付单 ' . $no . ' 不存在']); exit; }
    $st = (string) ($dv['deliverystatus'] ?? '待拣配');
    if ($st === '已取消') { echo json_encode(['ok' => false, 'msg' => '交付单已取消，不可过账']); exit; }
    if ((string) ($dv['goodsmovementstatus'] ?? '') === '已过账') { echo json_encode(['ok' => false, 'msg' => '交付单 ' . $no . ' 已过账发货，请勿重复']); exit; }
    $rows = (array) ($dv['_subs']['items'] ?? []);
    $items = [];
    foreach ($rows as $r) {
        $q = (float) ($r['pickedquantity'] ?? 0);
        if ($q <= 0) continue;
        $items[] = [
            'item_no' => (string) ($r['item_no'] ?? '1'), 'material' => (string) ($r['material'] ?? ''),
            'quantity' => (string) $q, 'unit' => (string) ($r['salesunit'] ?? 'kg'),
            'plant' => (string) ($dv['plant'] ?? ''), 'storagelocation' => (string) ($r['storagelocation'] ?? ($dv['storagelocation'] ?? '')),
            'batch' => (string) ($r['batch'] ?? ''), 'goodsmovementtype' => '601-发货',
            'reference' => 'DL:' . $no,
        ];
    }
    if (!$items) { echo json_encode(['ok' => false, 'msg' => '交付单无已拣配行项目，无法过账（先拣配）']); exit; }
    $ck = checkStock($pdo, $items);
    if (!$ck['ok']) { echo json_encode($ck); exit; }
    $so = (string) ($dv['salesorder'] ?? '');
    $r = postMaterialDoc($pdo, $who, 'DL-PGI-' . date('Ymd') . '-' . $no, '601-发货', '交付过账发货 ' . $no . ($so ? '（' . $so . '）' : ''), $items, ['delivery' => $no]);
    if (!$r['ok']) { echo json_encode($r); exit; }
    /* 回写交付单 */
    foreach ($rows as &$rr) {
        $q = (float) ($rr['pickedquantity'] ?? 0);
        $rr['goodsissuequantity'] = (string) round($q, 3);
    }
    unset($rr);
    $dv['_subs']['items'] = $rows;
    $dv['deliverystatus'] = '已过账';
    $dv['goodsmovementstatus'] = '已过账';
    $dv['actualgoodsmovementdate'] = date('Y-m-d');
    $dv['materialdocument'] = (string) ($r['doc_id'] ?? '');
    $dv['status'] = '已过账';
    $dv['updated_at'] = date('Y-m-d H:i:s');
    dvUpdate((int) $dv['_id'], $dv);
    /* 回写销售订单（已发货） */
    if ($so !== '') {
        updateOrderStatus($pdo, 'sales_order', 'salesorder', $so, '已发货', [
            'overalldeliverystatus' => '完全交货', 'orderisdelivered' => '是',
        ]);
    }
    echo json_encode(['ok' => true, 'delivery' => $no, 'doc_id' => (int) ($r['doc_id'] ?? 0),
        'msg' => '过账发货完成：' . $no . ' → 凭证 ' . (int) ($r['doc_id'] ?? 0) . '，台账已扣减' . ($so ? '，订单 ' . $so . ' 已发货' : '')], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 取消（未过账可取消）── */
if ($method === 'POST' && $path === '/api/delivery/cancel') {
    $no = trim((string) ($in['delivery'] ?? ''));
    $reason = trim((string) ($in['reason'] ?? ''));
    if ($no === '') { echo json_encode(['ok' => false, 'msg' => '交付单号必填']); exit; }
    $dv = dvFind('delivery_order', 'delivery', $no);
    if (!$dv) { echo json_encode(['ok' => false, 'msg' => '交付单 ' . $no . ' 不存在']); exit; }
    if ((string) ($dv['goodsmovementstatus'] ?? '') === '已过账') { echo json_encode(['ok' => false, 'msg' => '已过账发货不可取消（先冲销凭证）']); exit; }
    $dv['deliverystatus'] = '已取消';
    $dv['status'] = '已取消';
    $dv['deliveryblockreason'] = $reason ?: '人工取消';
    $dv['updated_at'] = date('Y-m-d H:i:s');
    dvUpdate((int) $dv['_id'], $dv);
    echo json_encode(['ok' => true, 'delivery' => $no, 'msg' => '交付单 ' . $no . ' 已取消'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 交付单列表 ── */
if ($method === 'GET' && $path === '/api/delivery/list') {
    $rows = [];
    foreach (dvAll('delivery_order') as $dv) {
        $its = (array) ($dv['_subs']['items'] ?? []);
        $first = $its[0] ?? [];
        $rows[] = [
            'id' => (int) ($dv['_id'] ?? 0),
            'delivery' => (string) ($dv['delivery'] ?? ''),
            'deliverytype' => (string) ($dv['deliverytype'] ?? ''),
            'salesorder' => (string) ($dv['salesorder'] ?? ''),
            'soldtoparty' => (string) ($dv['soldtoparty'] ?? ''),
            'deliverydate' => (string) ($dv['deliverydate'] ?? ''),
            'shippingpoint' => (string) ($dv['shippingpoint'] ?? ''),
            'carrier' => (string) ($dv['carrier'] ?? ''),
            'vehiclenumber' => (string) ($dv['vehiclenumber'] ?? ''),
            'deliverystatus' => (string) ($dv['deliverystatus'] ?? '待拣配'),
            'pickingstatus' => (string) ($dv['pickingstatus'] ?? '未拣配'),
            'goodsmovementstatus' => (string) ($dv['goodsmovementstatus'] ?? '未过账'),
            'materialdocument' => (string) ($dv['materialdocument'] ?? ''),
            'actualgoodsmovementdate' => (string) ($dv['actualgoodsmovementdate'] ?? ''),
            'items' => count($its),
            'firstmaterial' => (string) ($first['material'] ?? ''),
            'firstmatname' => (string) ($first['materialname'] ?? ''),
            'firstqty' => (string) ($first['deliveryquantity'] ?? ''),
            'firstunit' => (string) ($first['salesunit'] ?? ''),
            'picked' => array_sum(array_map(fn($x) => (float) ($x['pickedquantity'] ?? 0), $its)),
        ];
    }
    usort($rows, fn($a, $b) => $b['id'] <=> $a['id']);
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 交付单详情（含行项目拣配/过账明细）── */
if ($method === 'GET' && $path === '/api/delivery/detail') {
    $no = trim((string) ($_GET['delivery'] ?? ''));
    if ($no === '') { echo json_encode(['ok' => false, 'msg' => '交付单号必填']); exit; }
    $dv = dvFind('delivery_order', 'delivery', $no);
    if (!$dv) { echo json_encode(['ok' => false, 'msg' => '交付单 ' . $no . ' 不存在']); exit; }
    echo json_encode(['ok' => true, 'delivery' => $dv['delivery'] ?? $no,
        'salesorder' => (string) ($dv['salesorder'] ?? ''), 'soldtoparty' => (string) ($dv['soldtoparty'] ?? ''),
        'deliverystatus' => (string) ($dv['deliverystatus'] ?? ''), 'pickingstatus' => (string) ($dv['pickingstatus'] ?? ''),
        'goodsmovementstatus' => (string) ($dv['goodsmovementstatus'] ?? ''),
        'materialdocument' => (string) ($dv['materialdocument'] ?? ''),
        'shippingpoint' => (string) ($dv['shippingpoint'] ?? ''), 'carrier' => (string) ($dv['carrier'] ?? ''),
        'vehiclenumber' => (string) ($dv['vehiclenumber'] ?? ''), 'loadingdate' => (string) ($dv['loadingdate'] ?? ''),
        'items' => array_map(fn($x) => [
            'item_no' => (string) ($x['item_no'] ?? ''), 'material' => (string) ($x['material'] ?? ''),
            'materialname' => (string) ($x['materialname'] ?? ''), 'deliveryquantity' => (string) ($x['deliveryquantity'] ?? ''),
            'salesunit' => (string) ($x['salesunit'] ?? ''), 'pickedquantity' => (string) ($x['pickedquantity'] ?? ''),
            'goodsissuequantity' => (string) ($x['goodsissuequantity'] ?? ''),
            'batch' => (string) ($x['batch'] ?? ''), 'storagelocation' => (string) ($x['storagelocation'] ?? ''),
        ], (array) ($dv['_subs']['items'] ?? [])),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* 不匹配：静默返回，由 index.php 兜底 */
