<?php
/** 📦 物料异动 API（老路 2026-08-15 v3：出库闭环 + 逆向业务，SAP 移动类型体系）
 * 入库+：101收货 321放行 501/561期初 312转储入 602冲销发货 653客户退货 161退货收回 202冲销领料 262冲销发料 332冲销冻结 盘点盈
 * 出库-：102冲销收货 122退货供应商 201领料 261生产发料 311转储出 331冻结 601销售发货 654冲销退货 盘点亏
 * POST /api/matdoc/post         手动登记异动+过账
 * POST /api/matdoc/receive-po   采购收货（101，订单→凭证→台账+，回写采购订单）
 * POST /api/matdoc/confirm-prod 生产完工（101，订单→凭证→台账+，回写生产订单）
 * POST /api/matdoc/ship-so      销售发货（601，订单→凭证→台账-，回写销售订单）    【v3 新增】
 * POST /api/matdoc/issue-prod   生产发料（261，按组件→凭证→台账-，回写生产订单） 【v3 新增】
 * POST /api/matdoc/return-po    采购退货（122，→台账-，回写采购订单）            【v3 新增】
 * POST /api/matdoc/return-so    销售退货（653，→台账+，回写销售订单）            【v3 新增】
 * POST /api/matdoc/reverse      凭证冲销（反向移动类型→反向过账，原凭证标记）      【v3 新增】
 * GET  /api/matdoc/list | stock | po-detail | mo-detail | so-detail */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
/* 登录页/桌面页不拦截（否则 GET /login 被 401，登录页出不来） */
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
$pdo = Database::pdo();
$who = is_array($user) ? (string) ($user['username'] ?? 'admin') : (string) $user;

function jep(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/* 共享服务：物料凭证过账/库存校验/单据状态（matdoc + delivery 共用，防复制漂移） */
require_once __DIR__ . '/../core/MaterialDocService.php';



$in = json_decode(file_get_contents('php://input'), true) ?: [];
$method = $_SERVER['REQUEST_METHOD'];

/* ── 手动异动 ── */
/* 🔐 T08（2026-10-27）：执行台写接口角色闸——原实现只判登录不判人（任何登录用户可开单过账） */
if (isset($user) && (($method ?? 'GET') === 'POST')) {
    require_once __DIR__ . '/../core/RouteGuard.php';
    RouteGuard::requireAny($user, ['mm_admin','pp_admin','purchase','po_admin'], '物料异动过账');
}

if ($method === 'POST' && $path === '/api/matdoc/post') {
    $materialdocument = trim((string) ($in['materialdocument'] ?? ''));
    $items = $in['items'] ?? [];
    if ($materialdocument === '' || !is_array($items) || !$items) { echo json_encode(['ok' => false, 'msg' => '凭证号与异动明细必填']); exit; }
    $ck = checkStock($pdo, $items);
    if (!$ck['ok']) { echo json_encode($ck); exit; }
    $r = postMaterialDoc($pdo, $who, $materialdocument, (string) ($in['goodsmovementcode'] ?? '101-收货'), (string) ($in['materialdocumentheadertext'] ?? ''), $items);
    $r['materialdocument'] = $materialdocument;
    $r['msg'] = '凭证已登记并过账';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 采购收货（SAP 101）── */
if ($method === 'POST' && $path === '/api/matdoc/receive-po') {
    $po = trim((string) ($in['purchaseorder'] ?? ''));
    $items = $in['items'] ?? [];
    if ($po === '' || !is_array($items) || !$items) { echo json_encode(['ok' => false, 'msg' => '采购订单号与收货明细必填']); exit; }
    if (!findOrder($pdo, 'po_master', 'purchaseorder', $po)) { echo json_encode(['ok' => false, 'msg' => '采购订单 ' . $po . ' 不存在（请先建采购订单 f-po-master）']); exit; }
    $r = postMaterialDoc($pdo, $who, 'PO-REC-' . date('Ymd') . '-' . $po, '101-收货', '采购收货 ' . $po, $items);
    if (!$r['ok']) { echo json_encode($r); exit; }
    updateOrderStatus($pdo, 'po_master', 'purchaseorder', $po, '已收货');
    $r['purchaseorder'] = $po;
    $r['msg'] = '采购收货完成：' . $po . ' → 凭证 ' . $r['doc_id'] . '，台账已更新';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 生产完工（SAP 101 成品入库）── */
if ($method === 'POST' && $path === '/api/matdoc/confirm-prod') {
    $mo = trim((string) ($in['manufacturingorder'] ?? ''));
    $mat = trim((string) ($in['material'] ?? ''));
    $qty = (float) ($in['quantity'] ?? 0);
    if ($mo === '' || $mat === '' || $qty <= 0) { echo json_encode(['ok' => false, 'msg' => '生产订单号/物料/数量必填']); exit; }
    if (!findOrder($pdo, 'prod_order', 'manufacturingorder', $mo)) { echo json_encode(['ok' => false, 'msg' => '生产订单 ' . $mo . ' 不存在（请先建生产订单 f-prod-order）']); exit; }
    $item = [
        'item_no' => '1', 'material' => $mat, 'quantity' => (string) $qty,
        'unit' => (string) ($in['unit'] ?? 'kg'),
        'plant' => (string) ($in['plant'] ?? ''), 'storagelocation' => (string) ($in['storagelocation'] ?? ''),
        'batch' => (string) ($in['batch'] ?? ''), 'goodsmovementtype' => '101-收货',
        'reference' => 'MO:' . $mo,
    ];
    $r = postMaterialDoc($pdo, $who, 'MO-CFM-' . date('Ymd') . '-' . $mo, '101-收货', '生产完工收货 ' . $mo . ' ' . $mat, [$item]);
    if (!$r['ok']) { echo json_encode($r); exit; }
    updateOrderStatus($pdo, 'prod_order', 'manufacturingorder', $mo, '已确认', [
        'mfgorderconfirmedyieldqty' => (string) $qty,
        'orderisconfirmed' => '是', 'orderisdelivered' => '是',
    ]);
    $r['manufacturingorder'] = $mo;
    $r['msg'] = '生产完工确认：' . $mo . ' → ' . $mat . ' x' . $qty . ' 已入库，台账已更新';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 销售发货（SAP 601：订单→凭证→台账-，回写销售订单）【v3】── */
if ($method === 'POST' && $path === '/api/matdoc/ship-so') {
    $so = trim((string) ($in['salesorder'] ?? ''));
    $items = $in['items'] ?? [];
    if ($so === '' || !is_array($items) || !$items) { echo json_encode(['ok' => false, 'msg' => '销售订单号与发货明细必填']); exit; }
    $od = findOrder($pdo, 'sales_order', 'salesorder', $so);
    if (!$od) { echo json_encode(['ok' => false, 'msg' => '销售订单 ' . $so . ' 不存在（请先建销售订单 f-sales-order）']); exit; }
    /* 发货行项目默认 601 */
    foreach ($items as &$it) { if (empty($it['goodsmovementtype'])) $it['goodsmovementtype'] = '601-发货'; }
    unset($it);
    $ck = checkStock($pdo, $items);
    if (!$ck['ok']) { echo json_encode($ck); exit; }
    $r = postMaterialDoc($pdo, $who, 'SO-SHIP-' . date('Ymd') . '-' . $so, '601-发货', '销售发货 ' . $so, $items);
    if (!$r['ok']) { echo json_encode($r); exit; }
    updateOrderStatus($pdo, 'sales_order', 'salesorder', $so, '已发货', [
        'overalldeliverystatus' => '完全交货', 'orderisdelivered' => '是',
    ]);
    $r['salesorder'] = $so;
    $r['msg'] = '销售发货完成：' . $so . ' → 凭证 ' . $r['doc_id'] . '，台账已扣减';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 生产发料（SAP 261：按组件→凭证→台账-，回写生产订单）【v3】── */
if ($method === 'POST' && $path === '/api/matdoc/issue-prod') {
    $mo = trim((string) ($in['manufacturingorder'] ?? ''));
    $items = $in['items'] ?? [];
    if ($mo === '' || !is_array($items) || !$items) { echo json_encode(['ok' => false, 'msg' => '生产订单号与发料明细必填']); exit; }
    $od = findOrder($pdo, 'prod_order', 'manufacturingorder', $mo);
    if (!$od) { echo json_encode(['ok' => false, 'msg' => '生产订单 ' . $mo . ' 不存在']); exit; }
    foreach ($items as &$it) { if (empty($it['goodsmovementtype'])) $it['goodsmovementtype'] = '261-生产发料'; }
    unset($it);
    $ck = checkStock($pdo, $items);
    if (!$ck['ok']) { echo json_encode($ck); exit; }
    $r = postMaterialDoc($pdo, $who, 'MO-ISS-' . date('Ymd') . '-' . $mo, '261-生产发料', '生产发料 ' . $mo, $items);
    if (!$r['ok']) { echo json_encode($r); exit; }
    updateOrderStatus($pdo, 'prod_order', 'manufacturingorder', $mo, '已发料', ['orderisissued' => '是']);
    $r['manufacturingorder'] = $mo;
    $r['msg'] = '生产发料完成：' . $mo . ' → ' . count($items) . ' 项组件已扣减台账';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 采购退货（SAP 122：→台账-，回写采购订单）【v3】── */
if ($method === 'POST' && $path === '/api/matdoc/return-po') {
    $po = trim((string) ($in['purchaseorder'] ?? ''));
    $items = $in['items'] ?? [];
    if ($po === '' || !is_array($items) || !$items) { echo json_encode(['ok' => false, 'msg' => '采购订单号与退货明细必填']); exit; }
    if (!findOrder($pdo, 'po_master', 'purchaseorder', $po)) { echo json_encode(['ok' => false, 'msg' => '采购订单 ' . $po . ' 不存在']); exit; }
    foreach ($items as &$it) { if (empty($it['goodsmovementtype'])) $it['goodsmovementtype'] = '122-退货给供应商'; }
    unset($it);
    $ck = checkStock($pdo, $items);
    if (!$ck['ok']) { echo json_encode($ck); exit; }
    $r = postMaterialDoc($pdo, $who, 'PO-RET-' . date('Ymd') . '-' . $po, '122-退货给供应商', '采购退货 ' . $po, $items);
    if (!$r['ok']) { echo json_encode($r); exit; }
    updateOrderStatus($pdo, 'po_master', 'purchaseorder', $po, '已退货');
    $r['purchaseorder'] = $po;
    $r['msg'] = '采购退货完成：' . $po . ' → 台账已扣减';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 销售退货（SAP 653：→台账+，回写销售订单）【v3】── */
if ($method === 'POST' && $path === '/api/matdoc/return-so') {
    $so = trim((string) ($in['salesorder'] ?? ''));
    $items = $in['items'] ?? [];
    if ($so === '' || !is_array($items) || !$items) { echo json_encode(['ok' => false, 'msg' => '销售订单号与退货明细必填']); exit; }
    if (!findOrder($pdo, 'sales_order', 'salesorder', $so)) { echo json_encode(['ok' => false, 'msg' => '销售订单 ' . $so . ' 不存在']); exit; }
    foreach ($items as &$it) { if (empty($it['goodsmovementtype'])) $it['goodsmovementtype'] = '653-客户退货'; }
    unset($it);
    $r = postMaterialDoc($pdo, $who, 'SO-RET-' . date('Ymd') . '-' . $so, '653-客户退货', '销售退货 ' . $so, $items);
    if (!$r['ok']) { echo json_encode($r); exit; }
    updateOrderStatus($pdo, 'sales_order', 'salesorder', $so, '已退货', ['overalldeliverystatus' => '退货']);
    $r['salesorder'] = $so;
    $r['msg'] = '销售退货完成：' . $so . ' → 台账已回补';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 凭证冲销（反向移动类型→反向过账，原凭证标记）【v3】── */
if ($method === 'POST' && $path === '/api/matdoc/reverse') {
    $docNo = trim((string) ($in['materialdocument'] ?? ''));
    $reason = trim((string) ($in['reason'] ?? '冲销'));
    if ($docNo === '') { echo json_encode(['ok' => false, 'msg' => '凭证号必填']); exit; }
    /* 找原凭证 */
    $orig = null;
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'mat_doc\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d['materialdocument'] ?? '') === $docNo) { $orig = ['id' => (int) $r['id'], 'd' => $d]; break; }
    }
    if (!$orig) { echo json_encode(['ok' => false, 'msg' => '凭证 ' . $docNo . ' 不存在']); exit; }
    if ((string) ($orig['d']['status'] ?? '') === '已冲销') { echo json_encode(['ok' => false, 'msg' => '凭证 ' . $docNo . ' 已被冲销，不能重复冲销']); exit; }
    $items = (array) ($orig['d']['_subs']['items'] ?? []);
    if (!$items) { echo json_encode(['ok' => false, 'msg' => '原凭证无行项目，无法冲销']); exit; }
    /* 行项目反向：数量不变、移动类型取反向 */
    $revItems = [];
    foreach ($items as $it) {
        $rt = reverseType((string) ($it['goodsmovementtype'] ?? '101-收货'));
        $revItems[] = array_merge($it, ['goodsmovementtype' => $rt, 'reference' => 'REV:' . $docNo]);
    }
    $r = postMaterialDoc($pdo, $who, 'REV-' . date('Ymd') . '-' . $docNo, '102-冲销收货', '冲销凭证 ' . $docNo . '（' . $reason . '）', $revItems);
    if (!$r['ok']) { echo json_encode($r); exit; }
    /* 原凭证标记已冲销 + 关联 */
    $d = $orig['d'];
    $d['status'] = '已冲销';
    $d['reversed_by_doc'] = 'REV-' . date('Ymd') . '-' . $docNo;
    $d['reverse_reason'] = $reason;
    $d['updated_at'] = date('Y-m-d H:i:s');
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $orig['id']]);
    $r['msg'] = '冲销完成：' . $docNo . ' → ' . count($revItems) . ' 项反向过账，原凭证已标记冲销';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 检验→库存联动（判定 A-E → 回写台账质检状态 + 状态凭证，SAP 321放行/331冻结）【v3】── */
if ($method === 'POST' && $path === '/api/matdoc/inspect-decision') {
    $lot = trim((string) ($in['inspectionlot'] ?? ''));
    if ($lot === '') { echo json_encode(['ok' => false, 'msg' => '检验批号必填']); exit; }
    $insp = findOrder($pdo, 'insp_master', 'inspectionlot', $lot);
    if (!$insp) { echo json_encode(['ok' => false, 'msg' => '检验批 ' . $lot . ' 不存在（请先建检验批 f-insp-master）']); exit; }
    $decision = strtoupper(substr((string) ($in['decision'] ?? $insp['inspectionlotusagedecisioncode'] ?? ''), 0, 1));
    if ($decision === '' || !in_array($decision, ['A', 'B', 'C', 'D', 'E'])) { echo json_encode(['ok' => false, 'msg' => '判定代码需为 A(接收)/B(拒收)/C(让步)/D(返工)/E(报废)']); exit; }
    $statusMap = ['A' => '合格', 'C' => '合格(让步)', 'B' => '不合格', 'D' => '待返工', 'E' => '报废'];
    $moveMap   = ['A' => '321-质检放行', 'C' => '321-质检放行', 'B' => '331-冻结', 'D' => '331-冻结', 'E' => '331-冻结'];
    $followMap = ['A' => '放行', 'C' => '放行(让步)', 'B' => '冻结', 'D' => '冻结返工', 'E' => '报废'];
    $mat = (string) ($in['material'] ?? $insp['material'] ?? '');
    $batch = (string) ($in['batch'] ?? $insp['batch'] ?? '');
    $loc = (string) ($in['storagelocation'] ?? $insp['batchstoragelocation'] ?? '');
    $plant = (string) ($in['plant'] ?? $insp['plant'] ?? '');
    if ($mat === '') { echo json_encode(['ok' => false, 'msg' => '检验批缺少物料，无法联动']); exit; }
    $qty = (string) ($insp['inspectionlotquantity'] ?? '0');
    $item = [
        'item_no' => '1', 'material' => $mat, 'quantity' => $qty,
        'unit' => (string) ($insp['inspectionlotquantityunit'] ?? 'kg'),
        'plant' => $plant, 'storagelocation' => $loc, 'batch' => $batch,
        'goodsmovementtype' => $moveMap[$decision], 'quality_status' => $statusMap[$decision],
        'reference' => 'INSP:' . $lot,
    ];
    $r = postMaterialDoc($pdo, $who, 'INSP-' . date('Ymd') . '-' . $lot, $moveMap[$decision],
        '检验批 ' . $lot . ' 判定 ' . $decision . '（' . $followMap[$decision] . '）', [$item],
        ['decision' => $decision], true);
    if (!$r['ok']) { echo json_encode($r); exit; }
    /* 回写检验批判定字段 */
    updateOrderStatus($pdo, 'insp_master', 'inspectionlot', $lot, '已完成', [
        'inspectionlotusagedecisioncode' => $decision . '-' . $followMap[$decision],
        'inspectionlotqualityscore' => (string) ($in['score'] ?? $insp['inspectionlotqualityscore'] ?? ''),
        'insplotusgedcsnfollowupaction' => $followMap[$decision],
        'inspectionlotusagedecidedby' => $who,
        'inspectionlotusagedecidedon' => date('Y-m-d'),
        'insplotusagedecisiontime' => date('H:i:s'),
    ]);
    $r['inspectionlot'] = $lot;
    $r['msg'] = '检验联动完成：' . $lot . ' 判定' . $decision . ' → ' . $mat . ' 库存质检状态=「' . $statusMap[$decision] . '」';
    echo json_encode($r, JSON_UNESCAPED_UNICODE); exit;
}

/* ── 批次追溯链（一键追根：成品→内容物→原料，凭证+单据+配方/BOM 联动）【v3】── */
if ($method === 'GET' && $path === '/api/matdoc/trace') {
    $material = trim((string) ($_GET['material'] ?? ''));
    $batch = trim((string) ($_GET['batch'] ?? ''));
    if ($material === '') { echo json_encode(['ok' => false, 'msg' => '物料编码必填']); exit; }

    /* 1. 库存余额 */
    $stocks = [];
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'stock_master\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d['material'] ?? '') !== $material) continue;
        if ($batch !== '' && (string) ($d['batch'] ?? '') !== $batch) continue;
        $stocks[] = [
            'plant' => (string) ($d['plant'] ?? ''), 'storagelocation' => (string) ($d['storagelocation'] ?? ''),
            'batch' => (string) ($d['batch'] ?? ''), 'qty' => (string) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? '0'),
            'unit' => (string) ($d['materialbaseunit'] ?? ''), 'quality_status' => (string) ($d['quality_status'] ?? ''),
        ];
    }

    /* 2. 凭证流水（该物料+批次的全部移动） */
    $docs = [];
    foreach ($pdo->query('SELECT data_json, created_at FROM generic_records WHERE entity=\'mat_doc\' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $items = (array) ($d['_subs']['items'] ?? []);
        $hit = null;
        foreach ($items as $it) {
            if ((string) ($it['material'] ?? '') !== $material) continue;
            if ($batch !== '' && (string) ($it['batch'] ?? '') !== $batch) continue;
            $hit = $it; break;
        }
        if (!$hit) continue;
        $docs[] = [
            'materialdocument' => (string) ($d['materialdocument'] ?? ''),
            'goodsmovementtype' => (string) ($hit['goodsmovementtype'] ?? ''),
            'movementname' => moveName((string) ($hit['goodsmovementtype'] ?? '')),
            'qty' => (string) ($hit['quantity'] ?? '0'),
            'unit' => (string) ($hit['unit'] ?? ''),
            'batch' => (string) ($hit['batch'] ?? ''),
            'date' => (string) ($d['documentdate'] ?? ''),
            'by' => (string) ($d['createdbyuser'] ?? ''),
            'text' => (string) ($d['materialdocumentheadertext'] ?? ''),
            'reference' => (string) ($hit['reference'] ?? ''),
            'status' => (string) ($d['status'] ?? '已过账'),
        ];
    }

    /* 3. 关联单据（从 reference 提取 MO:/PO:/SO:/INSP:/REV:） */
    $refs = [];
    foreach ($docs as $x) {
        $ref = $x['reference'];
        if ($ref === '') continue;
        $detail = null;
        if (strpos($ref, 'MO:') === 0) { $v = substr($ref, 3); $o = findOrder($pdo, 'prod_order', 'manufacturingorder', $v); if ($o) $detail = ['type' => '生产订单', 'no' => $v, 'name' => (string) ($o['name'] ?? ''), 'material' => (string) ($o['material'] ?? ''), 'status' => (string) ($o['status'] ?? '')]; }
        elseif (strpos($ref, 'PO:') === 0) { $v = substr($ref, 3); $o = findOrder($pdo, 'po_master', 'purchaseorder', $v); if ($o) $detail = ['type' => '采购订单', 'no' => $v, 'name' => (string) ($o['name'] ?? ''), 'supplier' => (string) ($o['supplier'] ?? ''), 'status' => (string) ($o['status'] ?? '')]; }
        elseif (strpos($ref, 'SO:') === 0) { $v = substr($ref, 3); $o = findOrder($pdo, 'sales_order', 'salesorder', $v); if ($o) $detail = ['type' => '销售订单', 'no' => $v, 'name' => (string) ($o['name'] ?? ''), 'soldtoparty' => (string) ($o['soldtoparty'] ?? ''), 'status' => (string) ($o['status'] ?? '')]; }
        elseif (strpos($ref, 'INSP:') === 0) { $v = substr($ref, 5); $o = findOrder($pdo, 'insp_master', 'inspectionlot', $v); if ($o) $detail = ['type' => '检验批', 'no' => $v, 'name' => (string) ($o['name'] ?? ''), 'decision' => (string) ($o['inspectionlotusagedecisioncode'] ?? ''), 'status' => (string) ($o['status'] ?? '')]; }
        if ($detail && !in_array($detail['no'], array_column($refs, 'no'))) { $refs[] = $detail; }
    }

    /* 4. 上游（这物料从哪来/由什么构成）：
          - 内容物 → 配方 rel_content=物料 → 配方组件（原料/包材）
          - 产品 → 生产订单 material=物料 → 组件（内容物/原料） */
    $upstream = [];
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'frm_master\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d['rel_content'] ?? '') === $material && ($d['status'] ?? '') === '已发布') {
            foreach ((array) ($d['_subs']['components'] ?? []) as $c) {
                $upstream[] = ['kind' => '配方组件', 'via' => (string) ($d['name'] ?? ''), 'material' => (string) ($c['comp_code'] ?? ''), 'name' => (string) ($c['comp_name'] ?? ''), 'qty' => (string) ($c['comp_qty'] ?? '') . (string) ($c['comp_unit'] ?? '')];
            }
        }
        foreach ((array) ($d['_subs']['components'] ?? []) as $c) {
            if ((string) ($c['comp_code'] ?? '') === $material) {
                $upstream[] = ['kind' => '被配方引用', 'via' => (string) ($d['name'] ?? ''), 'material' => (string) ($d['rel_content'] ?? ($d['rel_product'] ?? '')), 'name' => '配方 ' . (string) ($d['name'] ?? ''), 'qty' => (string) ($c['comp_qty'] ?? '') . (string) ($c['comp_unit'] ?? '')];
            }
        }
    }
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'prod_order\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d['material'] ?? '') === $material) {
            foreach ((array) ($d['_subs']['components'] ?? []) as $c) {
                $upstream[] = ['kind' => '生产组件', 'via' => (string) ($d['manufacturingorder'] ?? ''), 'material' => (string) ($c['material'] ?? ''), 'name' => (string) ($d['name'] ?? ''), 'qty' => (string) ($c['componentquantity'] ?? '') . (string) ($c['componentunit'] ?? '')];
            }
        }
    }

    /* 5. 下游（这物料用在哪）：
          - 生产订单组件含物料 → 成品
          - 库存凭证出库 → 销售发货 */
    $downstream = [];
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'prod_order\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        foreach ((array) ($d['_subs']['components'] ?? []) as $c) {
            if ((string) ($c['material'] ?? '') === $material) {
                $downstream[] = ['kind' => '用于生产', 'no' => (string) ($d['manufacturingorder'] ?? ''), 'material' => (string) ($d['material'] ?? ''), 'name' => (string) ($d['name'] ?? ''), 'status' => (string) ($d['status'] ?? '')];
            }
        }
    }
    foreach ($docs as $x) {
        if (strpos((string) $x['goodsmovementtype'], '601') === 0) {
            $downstream[] = ['kind' => '销售发货', 'no' => (string) ($x['materialdocument'] ?? ''), 'material' => $material, 'name' => (string) ($x['text'] ?? ''), 'status' => '出库'];
        }
    }

    echo json_encode(['ok' => true, 'material' => $material, 'batch' => $batch,
        'stocks' => $stocks, 'docs' => $docs, 'refs' => $refs,
        'upstream' => array_slice($upstream, 0, 30), 'downstream' => array_slice($downstream, 0, 30)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 采购订单明细 ── */
if ($method === 'GET' && $path === '/api/matdoc/po-detail') {
    $po = trim((string) ($_GET['purchaseorder'] ?? ''));
    if ($po === '') { echo json_encode(['ok' => false, 'msg' => '采购订单号必填']); exit; }
    $d = findOrder($pdo, 'po_master', 'purchaseorder', $po);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '采购订单 ' . $po . ' 不存在']); exit; }
    $items = [];
    foreach ((array) ($d['_subs']['items'] ?? []) as $it) {
        $items[] = ['item_no' => (string) ($it['item_no'] ?? ''), 'material' => (string) ($it['material'] ?? ''),
            'quantity' => (string) ($it['quantity'] ?? ''), 'unit' => (string) ($it['unit'] ?? '')];
    }
    echo json_encode(['ok' => true, 'purchaseorder' => $po, 'supplier' => (string) ($d['supplier'] ?? ''),
        'status' => (string) ($d['status'] ?? ''), 'items' => $items], JSON_UNESCAPED_UNICODE); exit;
}

/* ── 生产订单明细 ── */
if ($method === 'GET' && $path === '/api/matdoc/mo-detail') {
    $mo = trim((string) ($_GET['manufacturingorder'] ?? ''));
    if ($mo === '') { echo json_encode(['ok' => false, 'msg' => '生产订单号必填']); exit; }
    $d = findOrder($pdo, 'prod_order', 'manufacturingorder', $mo);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '生产订单 ' . $mo . ' 不存在']); exit; }
    echo json_encode(['ok' => true, 'manufacturingorder' => $mo, 'material' => (string) ($d['material'] ?? ''),
        'totalquantity' => (string) ($d['totalquantity'] ?? ''), 'productionunit' => (string) ($d['productionunit'] ?? ''),
        'status' => (string) ($d['status'] ?? ''),
        'components' => array_map(fn($c) => [
            'material' => (string) ($c['material'] ?? ''), 'componentquantity' => (string) ($c['componentquantity'] ?? ''),
            'componentunit' => (string) ($c['componentunit'] ?? ''), 'storagelocation' => (string) ($c['storagelocation'] ?? ''),
            'backflush' => (string) ($c['backflush'] ?? ''),
        ], (array) ($d['_subs']['components'] ?? [])),
    ], JSON_UNESCAPED_UNICODE); exit;
}

/* ── 销售订单明细（v3：发货/退货联动带出）── */
if ($method === 'GET' && $path === '/api/matdoc/so-detail') {
    $so = trim((string) ($_GET['salesorder'] ?? ''));
    if ($so === '') { echo json_encode(['ok' => false, 'msg' => '销售订单号必填']); exit; }
    $d = findOrder($pdo, 'sales_order', 'salesorder', $so);
    if (!$d) { echo json_encode(['ok' => false, 'msg' => '销售订单 ' . $so . ' 不存在']); exit; }
    $items = [];
    foreach ((array) ($d['_subs']['items'] ?? []) as $it) {
        $items[] = ['item_no' => (string) ($it['item_no'] ?? ''), 'material' => (string) ($it['material'] ?? ''),
            'quantity' => (string) ($it['quantity'] ?? ''), 'unit' => (string) ($it['salesunit'] ?? ($it['unit'] ?? ''))];
    }
    echo json_encode(['ok' => true, 'salesorder' => $so, 'soldtoparty' => (string) ($d['soldtoparty'] ?? ''),
        'status' => (string) ($d['status'] ?? ''), 'items' => $items], JSON_UNESCAPED_UNICODE); exit;
}

/* ── 凭证流水 ── */
if ($method === 'GET' && $path === '/api/matdoc/list') {
    $st = $pdo->query('SELECT id, data_json, created_at FROM generic_records WHERE entity=\'mat_doc\' ORDER BY id DESC LIMIT 200');
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $out[] = [
            'id' => (int) $r['id'], 'code' => (string) ($d['code'] ?? ''),
            'materialdocument' => (string) ($d['materialdocument'] ?? ''),
            'goodsmovementcode' => (string) ($d['goodsmovementcode'] ?? ''),
            'movementname' => moveName((string) ($d['goodsmovementcode'] ?? '')),
            'documentdate' => (string) ($d['documentdate'] ?? ''),
            'createdbyuser' => (string) ($d['createdbyuser'] ?? ''),
            'items' => count((array) ($d['_subs']['items'] ?? [])),
            'text' => (string) ($d['materialdocumentheadertext'] ?? ''),
            'status' => (string) ($d['status'] ?? '已过账'),
            'reversed_by_doc' => (string) ($d['reversed_by_doc'] ?? ''),
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $out], JSON_UNESCAPED_UNICODE); exit;
}

/* ── 台账余额 ── */
if ($method === 'GET' && $path === '/api/matdoc/stock') {
    $st = $pdo->query('SELECT data_json FROM generic_records WHERE entity=\'stock_master\'');
    $rows = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $rows[] = [
            'material' => (string) ($d['material'] ?? ''), 'plant' => (string) ($d['plant'] ?? ''),
            'storagelocation' => (string) ($d['storagelocation'] ?? ''), 'batch' => (string) ($d['batch'] ?? ''),
            'qty' => (string) ($d['matlwrhsstkqtyinmatlbaseunit'] ?? '0'), 'unit' => (string) ($d['materialbaseunit'] ?? ''),
            'quality_status' => (string) ($d['quality_status'] ?? ''),
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE); exit;
}

/* 不匹配：静默返回，由 index.php 兜底 */
