<?php
/** 🔌 通用 ERP 连接器 API（老路 2026-08-15：SAP 基准 · 契约驱动 · 用友/金蝶同引擎）
 * GET  /api/erp/templates     契约模板库（SAP OData v4 基准/用友/金蝶/泛用）
 * GET  /api/erp/contracts     对接契约列表（复用 integration_contracts）
 * POST /api/erp/schedule      新建同步调度（cron）
 * GET  /api/erp/schedules     调度列表
 * POST /api/erp/schedule-run  立即执行调度（失败重试 3 次 + 告警）
 * POST /api/erp/schedule-toggle | schedule-delete
 * POST /api/erp/tick          扫描 cron 匹配调度（供外部定时调用）
 * POST /api/erp/metadata-save | metadata-check  字段变化监控（快照比对）
 * GET  /api/erp/raw | raw-data                  原生湖
 * POST /api/erp/preview | confirm               转换确认（只读铁律最后一步）
 * GET  /api/erp/runs          运行日志 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/Config.php';
require_once __DIR__ . '/../core/ErpConnector.php';
$user = $_SESSION['portal_user'] ?? null;
/* 登录页/桌面页不拦截（否则 GET /login 被 401，登录页出不来） */
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
$pdo = Database::pdo();

$in = json_decode(file_get_contents('php://input'), true) ?: [];
$method = $_SERVER['REQUEST_METHOD'];

/* ── 模板库 ── */
if ($method === 'GET' && $path === '/api/erp/templates') {
    $rows = [];
    foreach ($pdo->query('SELECT id, tpl_code, tpl_name, tpl_type, fields_json, content, enabled FROM contract_tpl ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'tpl_code' => (string) $r['tpl_code'], 'tpl_name' => (string) $r['tpl_name'],
            'tpl_type' => (string) $r['tpl_type'], 'content' => (string) $r['content'],
            'fields_json' => json_decode((string) $r['fields_json'], true) ?: [],
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 契约列表 ── */
if ($method === 'GET' && $path === '/api/erp/contracts') {
    $rows = [];
    foreach ($pdo->query('SELECT id, source_name, doc_type, direction, status, raw_db, confirmed_at, created_at FROM integration_contracts ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'id' => (int) $r['id'], 'source_name' => (string) $r['source_name'],
            'doc_type' => (string) $r['doc_type'], 'direction' => (string) $r['direction'],
            'status' => (string) $r['status'], 'raw_db' => (string) ($r['raw_db'] ?? ''),
            'confirmed_at' => (string) ($r['confirmed_at'] ?? ''), 'created_at' => (string) $r['created_at'],
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 调度 ── */
if ($method === 'POST' && $path === '/api/erp/schedule') {
    $cid = (int) ($in['contract_id'] ?? 0);
    $name = trim((string) ($in['name'] ?? ''));
    $cron = trim((string) ($in['cron'] ?? ''));
    $note = trim((string) ($in['note'] ?? ''));
    if ($cid <= 0 || $cron === '') { echo json_encode(['ok' => false, 'msg' => '契约与 cron 必填（如 0 2 * * * 每天2点）']); exit; }
    echo json_encode(ErpConnector::createSchedule($cid, $name, $cron, $note), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'GET' && $path === '/api/erp/schedules') {
    echo json_encode(['ok' => true, 'rows' => ErpConnector::listSchedules()], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/erp/schedule-run') {
    $id = (int) ($in['id'] ?? 0);
    if ($id <= 0) { echo json_encode(['ok' => false, 'msg' => '调度 ID 必填']); exit; }
    echo json_encode(ErpConnector::runSchedule($id, true), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/erp/schedule-toggle') {
    echo json_encode(ErpConnector::toggleSchedule((int) ($in['id'] ?? 0), (string) ($in['status'] ?? '停用')), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/erp/schedule-delete') {
    echo json_encode(ErpConnector::deleteSchedule((int) ($in['id'] ?? 0)), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/erp/tick') {
    echo json_encode(ErpConnector::tick(), JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 字段变化监控 ── */
if ($method === 'POST' && $path === '/api/erp/metadata-save') {
    $src = trim((string) ($in['source'] ?? ''));
    $body = (string) ($in['body'] ?? '');
    if ($src === '' || $body === '') { echo json_encode(['ok' => false, 'msg' => '来源与元数据内容必填']); exit; }
    echo json_encode(ErpConnector::saveMetadata($src, $body), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/erp/metadata-check') {
    $src = trim((string) ($in['source'] ?? ''));
    if ($src === '') { echo json_encode(['ok' => false, 'msg' => '来源必填']); exit; }
    echo json_encode(ErpConnector::checkMetadata($src), JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 原生湖 ── */
if ($method === 'GET' && $path === '/api/erp/raw') {
    echo json_encode(['ok' => true, 'rows' => ErpConnector::rawList()], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'GET' && $path === '/api/erp/raw-data') {
    $src = trim((string) ($_GET['source'] ?? ''));
    $ep = trim((string) ($_GET['endpoint'] ?? ''));
    $limit = (int) ($_GET['limit'] ?? 50);
    if ($src === '') { echo json_encode(['ok' => false, 'msg' => '来源必填']); exit; }
    echo json_encode(['ok' => true, 'rows' => ErpConnector::rawQuery($src, $ep, $limit)], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 转换确认 ── */
/* ── 📥 湖待确认计数（消费链可视化 2026-09-29）：原生湖 raw_payload 总数（=未经转换确认的外部数据）── */
if ($method === 'GET' && $path === '/api/erp/lake-count') {
    $total = 0;
    foreach (glob(dirname(__DIR__) . '/data/raw/*.db') as $f) {
        try {
            $lp = new PDO('sqlite:' . $f);
            $total += (int) $lp->query('SELECT COUNT(*) FROM raw_payload')->fetchColumn();
        } catch (Throwable $eL) { }
    }
    echo json_encode(['ok' => true, 'count' => $total]);
    exit;
}
if ($method === 'POST' && $path === '/api/erp/preview') {
    $cid = (int) ($in['contract_id'] ?? 0);
    if ($cid <= 0) { echo json_encode(['ok' => false, 'msg' => '契约 ID 必填']); exit; }
    $ep = trim((string) ($in['endpoint'] ?? ''));
    echo json_encode(ErpConnector::previewImport($cid, 5, $ep), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/erp/confirm') {
    $cid = (int) ($in['contract_id'] ?? 0);
    $entity = trim((string) ($in['target_entity'] ?? ''));
    $ids = array_map('intval', (array) ($in['ids'] ?? []));
    $ep = trim((string) ($in['endpoint'] ?? ''));
    if ($cid <= 0 || $entity === '' || !$ids) { echo json_encode(['ok' => false, 'msg' => '契约/目标实体/行 ID 必填']); exit; }
    echo json_encode(ErpConnector::confirmImport($cid, $entity, $ids, $ep), JSON_UNESCAPED_UNICODE);
    exit;
}

/* ── 运行日志 ── */
if ($method === 'GET' && $path === '/api/erp/runs') {
    $rows = [];
    foreach ($pdo->query('SELECT id, contract_id, status, rows, endpoint, error, created_at FROM integration_runs ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $rows[] = [
            'id' => (int) $r['id'], 'contract_id' => (int) $r['contract_id'],
            'status' => (string) $r['status'], 'rows' => (int) ($r['rows'] ?? 0),
            'endpoint' => (string) ($r['endpoint'] ?? ''), 'error' => (string) ($r['error'] ?? ''),
            'created_at' => (string) $r['created_at'],
        ];
    }
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_UNESCAPED_UNICODE);
    exit;
}

/* 不匹配：静默返回，由 index.php 兜底 */
