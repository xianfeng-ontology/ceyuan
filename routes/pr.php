<?php
/** 📝 采购申请 API（老路 2026-08-15：第一批①采购申请工作台）
 * POST /api/pr/convert-to-po      一键转采购订单（已批准 → 生成 PO 头+明细 → 回写 PR）
 * GET  /api/pr/supplier-advice    AI 货源建议（按物料查历史 PO 供应商频次）
 * GET  /api/pr/list               采购申请列表
 * GET  /api/pr/materials          物料建议（语音/点选带出，主数据镜像） */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
$user = $_SESSION['portal_user'] ?? null;
/* 登录页/桌面页不拦截（否则 GET /login 被 401，登录页出不来） */
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
$pdo = Database::pdo();
$who = is_array($user) ? (string) ($user['username'] ?? 'admin') : (string) $user;

/** 按字段找单据 */
function prFind(PDO $pdo, string $entity, string $field, string $value): ?array {
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        if ((string) ($d[$field] ?? '') === $value) return ['id' => (int) $r['id'], 'd' => $d];
    }
    return null;
}
/** 写 generic_records 并返回 id */
function prInsert(PDO $pdo, string $entity, array $d, string $who): int {
    $pdo->prepare('INSERT INTO generic_records (entity, data_json, created_by, created_at) VALUES (?,?,?,?)')
        ->execute([$entity, json_encode($d, JSON_UNESCAPED_UNICODE), $who, date('Y-m-d H:i:s')]);
    return (int) $pdo->lastInsertId();
}
/** 更新 generic_records */
function prUpdate(PDO $pdo, int $id, array $d): void {
    $pdo->prepare('UPDATE generic_records SET data_json=? WHERE id=?')->execute([json_encode($d, JSON_UNESCAPED_UNICODE), $id]);
}

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$method = $_SERVER['REQUEST_METHOD'];

/* ── 快速建单（一键：物料+数量 → REQ 自动编码 + 明细行，状态草稿）── */
/* 🔐 T08（2026-10-27）：执行台写接口角色闸——原实现只判登录不判人（任何登录用户可开单过账） */
if (isset($user) && (($method ?? 'GET') === 'POST')) {
    require_once __DIR__ . '/../core/RouteGuard.php';
    RouteGuard::requireAny($user, ['purchase','po_admin'], '采购申请');
}

if ($method === 'POST' && $path === '/api/pr/create') {
    $material = trim((string) ($in['material'] ?? ''));
    $qty = (float) ($in['quantity'] ?? 0);
    if ($material === '' || $qty <= 0) { echo json_encode(['ok' => false, 'msg' => '物料与需求数量必填']); exit; }
    /* REQ 编号唯一：取 MAX 流水防重复 */
    $prefix = 'REQ-' . date('Ymd') . '-';
    $maxSeq = 0;
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'pr_master\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $c = (string) ($d['purchaserequisition'] ?? '');
        if (strpos($c, $prefix) === 0) { $maxSeq = max($maxSeq, (int) substr($c, strlen($prefix))); }
    }
    $reqNo = $prefix . str_pad((string) ($maxSeq + 1), 3, '0', STR_PAD_LEFT);
    $unit = (string) ($in['unit'] ?? 'kg');
    $sup = trim((string) ($in['supplier'] ?? ''));
    $type = (string) ($in['type'] ?? '标准采购');
    $date = (string) ($in['deliverydate'] ?? date('Y-m-d'));
    /* 物料名称带出（主数据镜像） */
    $matName = '';
    foreach (['raw_master', 'pkg_master', 'wip_master', 'prod_master'] as $entity) {
        foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            if ((string) ($d['code'] ?? '') === $material) { $matName = (string) ($d['name'] ?? ''); break 2; }
        }
    }
    $d = [
        'code' => $reqNo,
        'name' => $type . '：' . ($matName ?: $material) . ' x' . $qty . $unit,
        'purchaserequisition' => $reqNo,
        'purchaserequisitiontype' => $type,
        'purreqndescription' => $type . ' ' . ($matName ?: $material),
        'requisitionername' => $who,
        'purreqnorigin' => (string) ($in['origin'] ?? '手工'),
        'creationdate' => date('Y-m-d'),
        'purchaserequisitionstatus' => '草稿',
        'status' => '草稿',
        'purchasingorganization' => (string) ($in['purchasingorganization'] ?? ''),
        'purchasinggroup' => (string) ($in['purchasinggroup'] ?? ''),
        'plant' => (string) ($in['plant'] ?? ''),
        '_subs' => ['items' => [[
            'purchaserequisitionitem' => '1',
            'material' => $material,
            'materialgroup' => '',
            'requestedquantity' => (string) $qty,
            'baseunit' => $unit,
            'deliverydate' => $date,
            'plant' => (string) ($in['plant'] ?? ''),
            'storagelocation' => (string) ($in['storagelocation'] ?? ''),
            'supplier' => $sup,
            'purchaserequisitionprice' => (string) (float) ($in['price'] ?? 0),
            'purreqnitemcurrency' => 'CNY',
            'purchasinggroup' => (string) ($in['purchasinggroup'] ?? ''),
            'purchaserequisitionitemtext' => (string) ($in['note'] ?? ''),
            'processingstatus' => '待处理',
        ]]],
    ];
    $id = prInsert($pdo, 'pr_master', $d, $who);
    /* 自动启动审批流（保存即入流，flow 91 标准审批链：经办→复核→审核→核定） */
    $flowStarted = false;
    try {
        require_once __DIR__ . '/../core/FlowEngine.php';
        $fr = FlowEngine::start(91, 'form:f-pr-master', $id, $reqNo, $d, is_array($user) ? $user : ['username' => $who]);
        $flowStarted = !empty($fr['ok']);
        if ($flowStarted) { $d['purchaserequisitionstatus'] = '审批中'; $d['status'] = '审批中'; prUpdate($pdo, $id, $d); }
    } catch (\Throwable $e) {}
    echo json_encode(['ok' => true, 'id' => $id, 'purchaserequisition' => $reqNo, 'flow_started' => $flowStarted,
        'msg' => '采购申请 ' . $reqNo . ' 已创建' . ($flowStarted ? '，审批流已启动' : '')], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 一键转采购订单 ── */
if ($method === 'POST' && $path === '/api/pr/convert-to-po') {
    $req = trim((string) ($in['purchaserequisition'] ?? ''));
    if ($req === '') { echo json_encode(['ok' => false, 'msg' => '采购申请号必填']); exit; }
    $pr = prFind($pdo, 'pr_master', 'purchaserequisition', $req);
    if (!$pr) { echo json_encode(['ok' => false, 'msg' => '采购申请 ' . $req . ' 不存在']); exit; }
    $d = $pr['d'];
    if ((string) ($d['purchaserequisitionstatus'] ?? '') !== '已批准') { echo json_encode(['ok' => false, 'msg' => '仅「已批准」的采购申请可转采购订单（当前：' . (string) ($d['purchaserequisitionstatus'] ?? '草稿') . '）']); exit; }
    if ((string) ($d['isclosed'] ?? '') === '是') { echo json_encode(['ok' => false, 'msg' => '该申请已关闭/已转单']); exit; }
    $items = (array) ($d['_subs']['items'] ?? []);
    if (!$items) { echo json_encode(['ok' => false, 'msg' => '申请无采购明细行，无法转单']); exit; }
    /* 生成 PO 号（唯一：PO-日期-序号） */
    $poNo = 'PO-' . date('Ymd') . '-' . str_pad((string) (rand(1, 999)), 3, '0', STR_PAD_LEFT);
    $poItems = [];
    $firstSupplier = '';
    foreach ($items as $i => $it) {
        if ($firstSupplier === '' && !empty($it['supplier'])) $firstSupplier = (string) $it['supplier'];
        $qty = (float) ($it['requestedquantity'] ?? 0);
        $price = (float) ($it['purchaserequisitionprice'] ?? 0);
        $poItems[] = [
            'item_no' => (string) ($it['purchaserequisitionitem'] ?? (string) ($i + 1)),
            'material' => (string) ($it['material'] ?? ''),
            'quantity' => (string) $qty,
            'unit' => (string) ($it['baseunit'] ?? 'kg'),
            'netamount' => (string) round($qty * $price, 2),
            'deliverydate' => (string) ($it['deliverydate'] ?? ''),
            'plant' => (string) ($it['plant'] ?? ''),
            'storagelocation' => (string) ($it['storagelocation'] ?? ''),
            'itemtext' => (string) ($it['purchaserequisitionitemtext'] ?? ''),
            'pr_reference' => $req,
        ];
    }
    $po = [
        'code' => 'PO-' . date('Ymd') . '-' . str_pad((string) (rand(1, 999)), 3, '0', STR_PAD_LEFT),
        'name' => '采购订单 ' . $poNo . '（源自 ' . $req . '）',
        'purchaseorder' => $poNo,
        'purchaseordertype' => '标准订单',
        'purchaseorderdate' => date('Y-m-d'),
        'supplier' => $firstSupplier ?: (string) ($d['supplier'] ?? ''),
        'purchasingorganization' => (string) ($d['purchasingorganization'] ?? ''),
        'purchasinggroup' => (string) ($d['purchasinggroup'] ?? ''),
        'companycode' => (string) ($d['companycode'] ?? ''),
        'plant' => (string) ($d['plant'] ?? ''),
        'documentcurrency' => 'CNY',
        'purchasingprocessingstatus' => '草稿',
        'status' => '草稿',
        'pr_source' => $req,
        '_subs' => ['items' => $poItems],
    ];
    $poId = prInsert($pdo, 'po_master', $po, $who);
    /* 回写 PR */
    $d['purchaserequisitionstatus'] = '已转采购订单';
    $d['purchasingdocument'] = $poNo;
    $d['purchasingdocumentitem'] = implode(',', array_column($poItems, 'item_no'));
    $d['isclosed'] = '是';
    $d['status'] = '已转采购订单';
    $d['updated_at'] = date('Y-m-d H:i:s');
    prUpdate($pdo, $pr['id'], $d);
    echo json_encode(['ok' => true, 'purchaseorder' => $poNo, 'po_id' => $poId, 'lines' => count($poItems),
        'msg' => '已生成采购订单 ' . $poNo . '（' . count($poItems) . ' 行，源自 ' . $req . '）'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── AI 货源建议：按物料查历史 PO 供应商频次 ── */
if ($method === 'GET' && $path === '/api/pr/supplier-advice') {
    $material = trim((string) ($_GET['material'] ?? ''));
    if ($material === '') { echo json_encode(['ok' => false, 'msg' => '物料编码必填']); exit; }
    $hist = []; // supplier => count
    foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'po_master\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        foreach ((array) ($d['_subs']['items'] ?? []) as $it) {
            if ((string) ($it['material'] ?? '') !== $material) continue;
            $sup = (string) ($d['supplier'] ?? '');
            if ($sup !== '') $hist[$sup] = ($hist[$sup] ?? 0) + 1;
        }
    }
    arsort($hist);
    $advice = [];
    foreach ($hist as $sup => $cnt) { $advice[] = ['supplier' => $sup, 'count' => $cnt]; }
    echo json_encode(['ok' => true, 'material' => $material, 'advice' => array_slice($advice, 0, 5)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 物料建议（主数据镜像：原料/包材/内容物/产品 编码+名称）── */
if ($method === 'GET' && $path === '/api/pr/materials') {
    $kw = trim((string) ($_GET['kw'] ?? ''));
    $out = [];
    foreach (['raw_master', 'pkg_master', 'wip_master', 'prod_master'] as $entity) {
        foreach ($pdo->query('SELECT data_json FROM generic_records WHERE entity=\'' . $entity . '\'')->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $d = json_decode((string) $r['data_json'], true) ?: [];
            $code = (string) ($d['code'] ?? '');
            $name = (string) ($d['name'] ?? '');
            if ($code === '' || $code === '(待编号)') continue;
            if ($kw !== '' && stripos($code, $kw) === false && stripos($name, $kw) === false) continue;
            $out[] = ['code' => $code, 'name' => $name ?: $code, 'entity' => $entity];
            if (count($out) >= 20) break 2;
        }
    }
    echo json_encode(['ok' => true, 'rows' => $out], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 采购申请列表 ── */
if ($method === 'GET' && $path === '/api/pr/list') {
    $rows = [];
    foreach ($pdo->query('SELECT id, data_json FROM generic_records WHERE entity=\'pr_master\' ORDER BY id DESC LIMIT 200')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string) $r['data_json'], true) ?: [];
        $rows[] = [
            'id' => (int) $r['id'],
            'purchaserequisition' => (string) ($d['purchaserequisition'] ?? $d['code'] ?? ''),
            'name' => (string) ($d['name'] ?? ''),
            'type' => (string) ($d['purchaserequisitiontype'] ?? ''),
            'status' => (string) ($d['purchaserequisitionstatus'] ?? ($d['status'] ?? '草稿')),
            'requestor' => (string) ($d['requisitionername'] ?? ''),
            'date' => (string) ($d['creationdate'] ?? ''),
            'items' => count((array) ($d['_subs']['items'] ?? [])),
            'purchasingdocument' => (string) ($d['purchasingdocument'] ?? ''),
            'origin' => (string) ($d['purreqnorigin'] ?? ''),
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* 不匹配：静默返回，由 index.php 兜底 */
