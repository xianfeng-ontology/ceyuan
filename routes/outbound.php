<?php
/** 🔄 回传过账接口（routes：队列/发送/重试/列表） */
$user = $_SESSION['portal_user'] ?? null;
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
require_once __DIR__ . '/../core/OutboundService.php';

if ($method === 'GET' && $path === '/api/outbound/list') {
    echo json_encode(['ok' => true, 'rows' => OutboundService::list((int) ($_GET['limit'] ?? 30))], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/outbound/send') {
    $id = (int) ($in['id'] ?? 0);
    $force = !empty($in['force']);
    if ($id <= 0) { echo json_encode(['ok' => false, 'msg' => '回传 ID 必填']); exit; }
    echo json_encode(OutboundService::send($id, $force), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'POST' && $path === '/api/outbound/process') {
    echo json_encode(OutboundService::process((int) ($in['limit'] ?? 10)), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'GET' && $path === '/api/outbound/status') {
    echo json_encode(['ok' => true, 'enabled' => OutboundService::enabled(), 'target' => OutboundService::targetUrl()], JSON_UNESCAPED_UNICODE);
    exit;
}
