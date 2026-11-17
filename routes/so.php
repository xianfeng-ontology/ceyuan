<?php
/** 🚚 销售订单执行台 API（老路 2026-08-15：第一批③——订单→生产→发货→开票全链状态，一键触达）
 * 链：销售订单 → 生产订单（自产）→ 销售发货（601）→ 开票（sales_invoice）
 * GET  /api/so/board       全链聚合视图（每单四环节状态 + 触达数据）
 * GET  /api/so/invoices    开票列表
 * POST /api/so/confirm     确认销售订单（新建→已确认）
 * POST /api/so/create-prod 一键开生产订单（自产物料 → MO + BOM 组件展开）
 * POST /api/so/bill        开票（建 sales_invoice + 回写销售订单开票状态） */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
/* 登录页/桌面页不拦截（否则 GET /login 被 401，登录页出不来） */
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
$pdo = Database::pdo();
$who = is_array($user) ? (string) ($user['username'] ?? 'admin') : (string) $user;

function soAll(string $entity): array {
    global $pdo;
    $out = [];
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $d['_id'] = (int) $r['id'];
        $out[] = $d;
    }
    return $out;
}
function soInsert(string $entity, array $d, string $who): int {
    global $pdo;
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (?,?,?,?)')
        ->execute([$entity, json_encode($d, JSON_UNESCAPED_UNICODE), $who, date('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
}
function soUpdate(int $id, array $d): void {
    global $pdo;
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
}
function soFind(string $entity, string $field, string $value): ?array {
    foreach (soAll($entity) as $d) { if ((string) ($d[$field] ?? '') === $value) return $d; }
    return null;
}
/** 唯一编号（MAX 流水防重复）：前缀-日期-3位序号 */
function soNo(string $prefix): string {
    global $pdo;
    $pre = $prefix . '-' . date('Ymd') . '-';
    $max = 0;
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity IN (\'sales_invoice\',\'prod_order\')')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        foreach (['invoice', 'manufacturingorder'] as $k) {
            $c = (string) ($d[$k] ?? '');
            if (strpos($c, $pre) === 0) $max = max($max, (int) substr($c, strlen($pre)));
        }
    }
    return $pre . str_pad((string) ($max + 1), 3, '0', STR_PAD_LEFT);
}
/** 物料名称（主数据反查） */
function soMatName(string $code): string {
    foreach (['raw_master', 'pkg_master', 'wip_master', 'prod_master'] as $e) {
        foreach (soAll($e) as $m) {
            if ((string) ($m['code'] ?? '') === $code) return (string) ($m['name'] ?? '');
        }
    }
    return '';
}
/** 自产判定：PRD/WIP 前缀或 frm_master 已发布配方产出 */
function soSelfMade(string $material): bool {
    if (strpos($material, 'PRD') === 0 || strpos($material, 'WIP') === 0) return true;
    foreach (soAll('frm_master') as $f) {
        if ((string) ($f['rel_content'] ?? '') === $material && ($f['status'] ?? '') === '已发布') return true;
    }
    return false;
}
/** 找物料配方（已发布） */
function soFormula(string $material): ?array {
    foreach (soAll('frm_master') as $f) {
        if ((string) ($f['rel_content'] ?? '') === $material && ($f['status'] ?? '') === '已发布') return $f;
    }
    return null;
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$method = $_SERVER['REQUEST_METHOD'];

/* ── 全链聚合视图 ── */
if ($method === 'GET' && $path === '/api/so/board') {
    $mofield = [];  // salesorder => 生产订单 data
    foreach (soAll('prod_order') as $mo) {
        $so = (string) ($mo['salesorder'] ?? '');
        if ($so === '') continue;
        if (!isset($mofield[$so])) $mofield[$so] = $mo;
    }
    $shipDocs = []; // salesorder => 发货凭证（601，header text 含 SO 号）
    $soNos = [];
    foreach (soAll('sales_order') as $sd) { $n = (string) ($sd['salesorder'] ?? ''); if ($n !== '') $soNos[$n] = true; }
    foreach (soAll('mat_doc') as $doc) {
        if (strpos((string) ($doc['goodsmovementcode'] ?? ''), '601') !== 0) continue;
        $txt = (string) ($doc['materialdocumentheadertext'] ?? '');
        foreach ($soNos as $no => $_) {
            if (strpos($txt, $no) !== false && !isset($shipDocs[$no])) $shipDocs[$no] = $doc;
        }
    }
    $invBySo = []; // salesorder => 发票 data
    foreach (soAll('sales_invoice') as $iv) {
        $so = (string) ($iv['salesorder'] ?? '');
        if ($so !== '' && !isset($invBySo[$so])) $invBySo[$so] = $iv;
    }
    $rows = [];
    foreach (soAll('sales_order') as $d) {
        $so = (string) ($d['salesorder'] ?? '');
        $items = (array) ($d['_subs']['items'] ?? []);
        $first = $items[0] ?? [];
        $mo = $mofield[$so] ?? null;
        $doc = $shipDocs[$so] ?? null;
        $iv = $invBySo[$so] ?? null;
        $status = (string) ($d['status'] ?? '新建');
        /* 四环节状态 */
        $prod = $mo ? ['done' => true, 'no' => (string) ($mo['manufacturingorder'] ?? ''), 'st' => (string) ($mo['status'] ?? ''),
                       'id' => (int) ($mo['_id'] ?? 0)] : ['done' => false, 'no' => '', 'st' => '', 'id' => 0];
        $ship = $doc ? ['done' => true, 'no' => (string) ($doc['materialdocument'] ?? ''), 'id' => (int) ($doc['_id'] ?? 0)]
                     : ['done' => in_array($status, ['已发货', '已退货'], true), 'no' => '', 'id' => 0];
        $bill = $iv ? ['done' => true, 'no' => (string) ($iv['invoice'] ?? ''), 'amt' => (string) ($iv['invoicetotalamount'] ?? ''),
                       'id' => (int) ($iv['_id'] ?? 0)]
                    : ['done' => false, 'no' => '', 'amt' => '', 'id' => 0];
        $rows[] = [
            'id' => (int) ($d['_id'] ?? 0),
            'salesorder' => $so, 'name' => (string) ($d['name'] ?? ''),
            'salesordertype' => (string) ($d['salesordertype'] ?? '标准订单'),
            'salesorderdate' => (string) ($d['salesorderdate'] ?? ''),
            'soldtoparty' => (string) ($d['soldtoparty'] ?? ''),
            'totalnetamount' => (string) ($d['totalnetamount'] ?? ''),
            'status' => $status,
            'overalldeliverystatus' => (string) ($d['overalldeliverystatus'] ?? '未交货'),
            'billingstatus' => (string) ($d['billingstatus'] ?? '未开票'),
            'items' => count($items),
            'firstmaterial' => (string) ($first['material'] ?? ''),
            'firstmatname' => soMatName((string) ($first['material'] ?? '')),
            'firstqty' => (string) ($first['quantity'] ?? ''),
            'firstunit' => (string) ($first['salesunit'] ?? ''),
            'prod' => $prod, 'ship' => $ship, 'bill' => $bill,
        ];
    }
    usort($rows, fn($a, $b) => $b['id'] <=> $a['id']);
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 开票列表 ── */
if ($method === 'GET' && $path === '/api/so/invoices') {
    $rows = [];
    foreach (soAll('sales_invoice') as $iv) {
        $rows[] = [
            'id' => (int) ($iv['_id'] ?? 0),
            'invoice' => (string) ($iv['invoice'] ?? ''),
            'salesorder' => (string) ($iv['salesorder'] ?? ''),
            'soldtoparty' => (string) ($iv['soldtoparty'] ?? ''),
            'invoicedate' => (string) ($iv['invoicedate'] ?? ''),
            'invoicetotalamount' => (string) ($iv['invoicetotalamount'] ?? ''),
            'billingstatus' => (string) ($iv['billingstatus'] ?? '已开票'),
            'paymentstatus' => (string) ($iv['paymentstatus'] ?? '未收款'),
            'createdbyuser' => (string) ($iv['createdbyuser'] ?? ''),
        ];
    }
    usort($rows, fn($a, $b) => $b['id'] <=> $a['id']);
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 确认销售订单（新建→已确认）── */
/* 🔐 T08（2026-10-27）：执行台写接口角色闸——原实现只判登录不判人（任何登录用户可开单过账） */
if (isset($user) && (($method ?? 'GET') === 'POST')) {
    require_once __DIR__ . '/../core/RouteGuard.php';
    RouteGuard::requireAny($user, ['sales','sd_admin'], '销售单据');
}

if ($method === 'POST' && $path === '/api/so/confirm') {
    $so = trim((string) ($in['salesorder'] ?? ''));
    if ($so === '') { echo json_encode(['ok' => false, 'msg' => '销售订单号必填']); exit; }
    $d = soFind('sales_order', 'salesorder', $so);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '销售订单 ' . $so . ' 不存在']); exit; }
    $st = (string) ($d['status'] ?? '新建');
    if (in_array($st, ['已发货', '已退货', '已关闭'], true)) { echo json_encode(['ok' => false, 'msg' => '订单已' . $st . '，不可确认']); exit; }
    $d['status'] = '已确认';
    $d['salesdocapprovalstatus'] = '已批准';
    $d['updated_at'] = date('Y-m-d H:i:s');
    soUpdate((int) $d['_id'], $d);
    echo json_encode(['ok' => true, 'salesorder' => $so, 'msg' => '销售订单 ' . $so . ' 已确认（可进入生产/发货）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 一键开生产订单（销售订单 → 自产物料 → MO + BOM 组件）── */
if ($method === 'POST' && $path === '/api/so/create-prod') {
    $so = trim((string) ($in['salesorder'] ?? ''));
    if ($so === '') { echo json_encode(['ok' => false, 'msg' => '销售订单号必填']); exit; }
    $d = soFind('sales_order', 'salesorder', $so);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '销售订单 ' . $so . ' 不存在']); exit; }
    $st = (string) ($d['status'] ?? '新建');
    if (in_array($st, ['已发货', '已退货', '已关闭'], true)) { echo json_encode(['ok' => false, 'msg' => '订单已' . $st . '，不可开生产']); exit; }
    foreach (soAll('prod_order') as $mo) {
        if ((string) ($mo['salesorder'] ?? '') === $so) {
            echo json_encode(['ok' => false, 'msg' => '该订单已有生产订单 ' . (string) ($mo['manufacturingorder'] ?? '') . '，请勿重复开单'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }
    $items = (array) ($d['_subs']['items'] ?? []);
    if (!$items) { echo json_encode(['ok' => false, 'msg' => '销售订单无行项目，无法开生产']); exit; }
    /* 取第一行自产物料（PRD/WIP 或有配方）；全外购则报错提示走采购 */
    $mat = ''; $qty = 0; $unit = 'kg';
    foreach ($items as $it) {
        $m = (string) ($it['material'] ?? '');
        if ($m !== '' && soSelfMade($m)) { $mat = $m; $qty = (float) ($it['quantity'] ?? 0); $unit = (string) ($it['salesunit'] ?? 'kg'); break; }
    }
    if ($mat === '') {
        echo json_encode(['ok' => false, 'msg' => '订单行项目均为外购物料（无 PRD/WIP/配方），请走采购链（MRP 转采购申请）'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $moNo = soNo('MO');
    $components = [];
    $f = soFormula($mat);
    if ($f) {
        $cfg = (float) ($f['config_qty'] ?? 0);
        $factor = $cfg > 0 ? $qty / $cfg : 1.0;
        foreach ((array) ($f['_subs']['components'] ?? []) as $c) {
            if (!empty($c['disabled'])) continue;
            $cm = (string) ($c['comp_code'] ?? '');
            $cq = (float) ($c['comp_qty'] ?? 0) * $factor;
            if ($cm === '' || $cq <= 0) continue;
            $components[] = ['material' => $cm, 'componentquantity' => (string) round($cq, 3),
                'componentunit' => (string) ($c['comp_unit'] ?? 'kg'), 'storagelocation' => '',
                'requirementdate' => date('Y-m-d'), 'goodsreceiptquantity' => '', 'withdrawnquantity' => '', 'backflush' => ''];
        }
    }
    $mo = [
        'code' => $moNo, 'name' => '生产订单 ' . $moNo . '（销售 ' . $so . '）',
        'manufacturingorder' => $moNo, 'manufacturingordertype' => '标准订单',
        'material' => $mat, 'totalquantity' => (string) round($qty, 3), 'productionunit' => $unit,
        'salesorder' => $so, 'goodsrecipientname' => (string) ($d['soldtoparty'] ?? ''),
        'mfgordercreationdate' => date('Y-m-d'),
        'mfgorderplannedstartdate' => date('Y-m-d'), 'mfgorderplannedenddate' => date('Y-m-d', strtotime('+7 day')),
        'orderisreleased' => '否', 'orderisconfirmed' => '否', 'orderisdelivered' => '否',
        'status' => '已创建',
        '_subs' => ['components' => $components],
    ];
    $mid = soInsert('prod_order', $mo, $who);
    if (!in_array($st, ['生产中', '已确认', '已发货'], true)) { $d['status'] = '生产中'; }
    $d['updated_at'] = date('Y-m-d H:i:s');
    soUpdate((int) $d['_id'], $d);
    echo json_encode(['ok' => true, 'salesorder' => $so, 'manufacturingorder' => $moNo, 'material' => $mat,
        'qty' => (string) round($qty, 3), 'unit' => $unit, 'components' => count($components),
        'msg' => '已开生产订单 ' . $moNo . '：' . $mat . ' x' . round($qty, 3) . $unit . '（组件 ' . count($components) . ' 项）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 开票（建 sales_invoice + 回写销售订单）── */
if ($method === 'POST' && $path === '/api/so/bill') {
    $so = trim((string) ($in['salesorder'] ?? ''));
    if ($so === '') { echo json_encode(['ok' => false, 'msg' => '销售订单号必填']); exit; }
    $d = soFind('sales_order', 'salesorder', $so);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '销售订单 ' . $so . ' 不存在']); exit; }
    if ((string) ($d['billingstatus'] ?? '') === '已开票') { echo json_encode(['ok' => false, 'msg' => '订单 ' . $so . ' 已开票，请勿重复开']); exit; }
    if (!in_array((string) ($d['status'] ?? ''), ['已发货', '已退货'], true)) {
        echo json_encode(['ok' => false, 'msg' => '订单未发货，不能开票（先完成销售发货）']); exit;
    }
    $amt = (float) ($in['invoicenetamount'] ?? 0);
    if ($amt <= 0) { $amt = (float) ($d['totalnetamount'] ?? 0); }
    $amt = round($amt, 2);
    $invNo = soNo('INV');
    $iv = [
        'code' => $invNo, 'name' => '销售发票 ' . $invNo . '（' . $so . '）',
        'invoice' => $invNo, 'billingdocumenttype' => '标准发票',
        'salesorder' => $so, 'soldtoparty' => (string) ($d['soldtoparty'] ?? ''),
        'invoicedate' => (string) ($in['invoicedate'] ?? date('Y-m-d')),
        'billingdate' => (string) ($in['invoicedate'] ?? date('Y-m-d')),
        'invoicenetamount' => (string) $amt, 'invoicetaxamount' => '0.00', 'invoicetotalamount' => (string) $amt,
        'billingstatus' => '已开票', 'paymentstatus' => '未收款',
        'createdbyuser' => $who, 'creationdate' => date('Y-m-d'),
        'status' => '已开票',
    ];
    $iid = soInsert('sales_invoice', $iv, $who);
    $d['billingstatus'] = '已开票';
    $d['invoice'] = $invNo;
    $d['billingdate'] = (string) ($in['invoicedate'] ?? date('Y-m-d'));
    $d['updated_at'] = date('Y-m-d H:i:s');
    soUpdate((int) $d['_id'], $d);
    echo json_encode(['ok' => true, 'salesorder' => $so, 'invoice' => $invNo, 'amount' => (string) $amt,
        'msg' => '已开票 ' . $invNo . '：¥' . $amt . '（' . $so . '）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 销售退货订单（UAT03：退货订单 → 653 退货入库 → 质检）── */
if ($method === 'POST' && $path === '/api/so/return') {
    $salesorder = trim((string) ($in['salesorder'] ?? ''));
    $material = trim((string) ($in['material'] ?? ''));
    $qty = (float) ($in['quantity'] ?? 0);
    if ($salesorder === '' || $material === '' || $qty <= 0) { echo json_encode(['ok' => false, 'msg' => '原订单/物料/退货数量必填']); exit; }
    /* 原订单客户 */
    $cust = '';
    foreach (soAll('sales_order') as $sd) {
        if ((string) ($sd['salesorder'] ?? '') === $salesorder) { $cust = (string) ($sd['soldtoparty'] ?? ''); break; }
    }
    $no = 'RO-' . date('Ymd') . '-' . str_pad((string) (rand(1, 999)), 3, '0', STR_PAD_LEFT);
    $d = [
        'code' => $no, 'name' => '退货 ' . $salesorder . ' → ' . $material . ' x' . $qty,
        'returnorder' => $no, 'salesorder' => $salesorder, 'soldtoparty' => $cust,
        'material' => $material, 'quantity' => (string) $qty,
        'baseunit' => (string) ($in['baseunit'] ?? '箱'),
        'returnreason' => (string) ($in['returnreason'] ?? '其他'),
        'status' => '新建',
    ];
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (\'return_order\',?,?,datetime(\'now\',\'localtime\'))')
        ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $who]);
    echo json_encode(['ok' => true, 'returnorder' => $no, 'salesorder' => $salesorder, 'msg' => '退货订单已建 ' . $no . '（下一步：653 退货入库）'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'GET' && $path === '/api/so/returns') {
    $rows = [];
    foreach (soAll('return_order') as $r) {
        $rows[] = ['returnorder' => (string) ($r['returnorder'] ?? ''), 'salesorder' => (string) ($r['salesorder'] ?? ''),
            'soldtoparty' => (string) ($r['soldtoparty'] ?? ''), 'material' => (string) ($r['material'] ?? ''),
            'quantity' => (string) ($r['quantity'] ?? ''), 'status' => (string) ($r['status'] ?? '')];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 客户信用管理（UAT13：信用额度/冻结/订单信用校验）── */
if ($method === 'POST' && $path === '/api/cus/credit') {
    $customer = trim((string) ($in['customer'] ?? ''));
    if ($customer === '') { echo json_encode(['ok' => false, 'msg' => '客户必填']); exit; }
    $up = false;
    foreach (soAll('cus_master') as $cm) {
        $nm = (string) ($cm['name'] ?? '');
        $cd = (string) ($cm['code'] ?? '');
        if ($nm !== $customer && $cd !== $customer) continue;
        $d = $cm;
        if (isset($in['credit_limit'])) $d['credit_limit'] = (string) ($in['credit_limit']);
        if (isset($in['credit_status'])) $d['credit_status'] = (string) ($in['credit_status']);
        if (isset($in['credit_risk_class'])) $d['credit_risk_class'] = (string) ($in['credit_risk_class']);
        unset($d['_id']);
        $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (int) $cm['_id']]);
        $up = true;
    }
    if (!$up) {
        /* 客户主数据不存在则直接建一条（UAT 测试快捷路径） */
        $d = ['code' => 'CUS-' . date('Ymd') . '-' . str_pad((string) (rand(1, 999)), 3, '0', STR_PAD_LEFT), 'name' => $customer,
            'credit_limit' => (string) ($in['credit_limit'] ?? '0'), 'credit_used' => '0',
            'credit_status' => (string) ($in['credit_status'] ?? '正常'),
            'credit_risk_class' => (string) ($in['credit_risk_class'] ?? 'C')];
        $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (\'cus_master\',?,?,datetime(\'now\',\'localtime\'))')
            ->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $who]);
    }
    echo json_encode(['ok' => true, 'msg' => '客户信用已维护：' . $customer . '（额度 ' . ($in['credit_limit'] ?? '保留') . ' / 状态 ' . ($in['credit_status'] ?? '保留') . '）'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/so/credit-check') {
    /* 订单信用校验（UAT13：创建订单时检查信用状态与额度） */
    $salesorder = trim((string) ($in['salesorder'] ?? ''));
    $amount = (float) ($in['amount'] ?? 0);
    $target = null;
    foreach (soAll('sales_order') as $sd) {
        if ((string) ($sd['salesorder'] ?? '') === $salesorder) { $target = $sd; break; }
    }
    if (!$target) { echo json_encode(['ok' => false, 'msg' => '订单不存在']); exit; }
    $cust = (string) ($target['soldtoparty'] ?? '');
    $custRow = null;
    foreach (soAll('cus_master') as $cm) {
        if ((string) ($cm['name'] ?? '') === $cust || (string) ($cm['code'] ?? '') === $cust) { $custRow = $cm; break; }
    }
    if (!$custRow) {
        echo json_encode(['ok' => false, 'pass' => false, 'msg' => '客户 ' . $cust . ' 无信用档案，请联系信用管理员维护'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $limit = (float) ($custRow['credit_limit'] ?? 0);
    $used = (float) ($custRow['credit_used'] ?? 0);
    $status = (string) ($custRow['credit_status'] ?? '正常');
    if ($status === '冻结') {
        echo json_encode(['ok' => false, 'pass' => false, 'msg' => '客户 ' . $cust . ' 信用已冻结，订单需信用管理员解冻后才能发货'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ($limit > 0 && $used + $amount > $limit) {
        echo json_encode(['ok' => false, 'pass' => false, 'msg' => '信用额度不足：已用 ¥' . $used . ' + 本次 ¥' . $amount . ' > 额度 ¥' . $limit], JSON_UNESCAPED_UNICODE);
        exit;
    }
    /* 通过：占用信用额度并回写订单信用状态 */
    $d = $custRow; $d['credit_used'] = (string) ($used + $amount); unset($d['_id']);
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), (int) $custRow['_id']]);
    $d2 = $target; $d2['totalcreditcheckstatus'] = '通过'; unset($d2['_id']);
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d2, JSON_UNESCAPED_UNICODE), (int) $target['_id']]);
    echo json_encode(['ok' => true, 'pass' => true, 'msg' => '信用检查通过：' . $cust . ' 可用额度 ' . max(0, $limit - $used - $amount)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* 不匹配：静默返回，由 index.php 兜底 */

/* ── 订单知识图谱（订单 × 客户/料品/配方/执行 全貌，AI 注入数据源）── */
if ($method === 'GET' && $path === '/api/so/kgraph') {
    $so = trim((string) ($_GET['salesorder'] ?? ''));
    if ($so === '') { echo json_encode(['ok' => false, 'msg' => '销售订单号必填']); exit; }
    $pdo = Database::pdo();
    $kg = ['ok' => true, 'order' => null, 'customer' => null, 'items' => [], 'execution' => [], 'stats' => []];
    /* 订单本体 */
    $order = null;
    foreach (soAll('sales_order') as $d) {
        if ((string) ($d['salesorder'] ?? '') === $so) { $order = $d; break; }
    }
    if (!$order) { echo json_encode(['ok' => false, 'msg' => '订单不存在']); exit; }
    $kg['order'] = [
        'no' => (string) ($order['salesorder'] ?? ''), 'type' => (string) ($order['salesordertype'] ?? ''),
        'customer' => (string) ($order['soldtoparty'] ?? ''), 'status' => (string) ($order['status'] ?? ''),
        'amount' => (string) ($order['totalnetamount'] ?? ''),
    ];
    /* 类别链工具：code → 名称链（向上到根） */
    $catRows = [];
    foreach ($pdo->query('SELECT category_code, category_name, parent_code FROM cat_category')->fetchAll(PDO::FETCH_ASSOC) as $cr) {
        $catRows[$cr['category_code']] = $cr;
    }
    $chain = function (string $code) use ($catRows): array {
        $names = []; $guard = 0;
        while ($code !== '' && isset($catRows[$code]) && $guard++ < 8) {
            array_unshift($names, (string) $catRows[$code]['category_name']);
            $code = (string) $catRows[$code]['parent_code'];
        }
        return $names;
    };
    /* 客户图谱 */
    $cust = null;
    foreach (soAll('cus_master') as $d) {
        if (in_array((string) ($d['code'] ?? ''), [$so === '' ? '' : (string) ($order['soldtoparty'] ?? ''), (string) ($order['soldtoparty'] ?? '')], true) ||
            in_array((string) ($d['erp_code'] ?? ''), [(string) ($order['soldtoparty'] ?? '')], true)) { $cust = $d; break; }
    }
    if ($cust) {
        $kg['customer'] = ['code' => (string) ($cust['code'] ?? ''), 'name' => (string) ($cust['name'] ?? ''),
            'category_chain' => $chain((string) ($cust['resource_category'] ?? '')),
            'credit' => (string) ($cust['credit_status'] ?? '正常'), 'credit_limit' => (string) ($cust['credit_limit'] ?? '')];
    }
    /* 行项目 → 产品图谱 + 配方 BOM */
    foreach ((array) ($order['_subs']['items'] ?? []) as $it) {
        $mat = (string) ($it['material'] ?? ''); if ($mat === '') continue;
        $item = ['material' => $mat, 'name' => (string) ($it['materialname'] ?? $mat), 'qty' => (string) ($it['quantity'] ?? ''), 'unit' => (string) ($it['salesunit'] ?? ''), 'category_chain' => [], 'bom' => []];
        foreach (['raw_master', 'pkg_master', 'wip_master', 'prod_master'] as $e) {
            foreach (soAll($e) as $m) {
                if ((string) ($m['code'] ?? '') === $mat) {
                    $item['name'] = (string) ($m['name'] ?? $item['name']);
                    $item['category_chain'] = $chain((string) ($m['resource_category'] ?? ''));
                    break 2;
                }
            }
        }
        /* 配方 BOM（产品→原料 类别链） */
        foreach (soAll('frm_master') as $f) {
            if ((string) ($f['product_code'] ?? '') !== $mat) continue;
            foreach ((array) ($f['_subs']['components'] ?? []) as $c) {
                $cm = (string) ($c['comp_code'] ?? '');
                $cb = ['material' => $cm, 'name' => (string) ($c['comp_name'] ?? $cm), 'qty' => (string) ($c['comp_qty'] ?? ''), 'unit' => (string) ($c['comp_unit'] ?? ''), 'category_chain' => []];
                foreach (['raw_master', 'pkg_master', 'wip_master'] as $e) {
                    foreach (soAll($e) as $m) {
                        if ((string) ($m['code'] ?? '') === $cm) { $cb['category_chain'] = $chain((string) ($m['resource_category'] ?? '')); break 2; }
                    }
                }
                $item['bom'][] = $cb;
            }
            break;
        }
        $kg['items'][] = $item;
    }
    /* 执行情况：生产订单/发货/开票 */
    $moList = []; $ship = []; $bill = null;
    foreach (soAll('prod_order') as $d) { if (strpos((string) ($d['salesorder'] ?? ''), $so) !== false) $moList[] = ['mo' => (string) ($d['manufacturingorder'] ?? ''), 'qty' => (string) ($d['quantity'] ?? ''), 'status' => (string) ($d['status'] ?? '')]; }
    foreach (soAll('mat_doc') as $d) { if (strpos((string) ($d['materialdocumentheadertext'] ?? ''), $so) !== false) $ship[] = ['doc' => (string) ($d['materialdocument'] ?? ''), 'type' => (string) ($d['goodsmovementcode'] ?? ''), 'qty' => (string) ($d['quantity'] ?? '')]; }
    foreach (soAll('sales_invoice') as $d) { if ((string) ($d['salesorder'] ?? '') === $so) { $bill = ['no' => (string) ($d['invoice'] ?? ''), 'amt' => (string) ($d['invoicetotalamount'] ?? ''), 'status' => (string) ($d['billingstatus'] ?? '')]; break; } }
    $kg['execution'] = ['mo' => $moList, 'ship_docs' => $ship, 'invoice' => $bill];
    $kg['stats'] = ['mo_count' => count($moList), 'ship_count' => count($ship), 'invoiced' => $bill ? $bill['amt'] : '未开票'];
    echo json_encode($kg, JSON_UNESCAPED_UNICODE);
    exit;
}
