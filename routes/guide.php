<?php
/** 🧭 作业引导 API（routes：/api/guide/ask + /api/guide/scenes） */
$user = $_SESSION['portal_user'] ?? null;
if (!$user && strpos((string) ($path ?? ''), '/api/') === 0) { http_response_code(401); echo json_encode(['ok' => false, 'msg' => '未登录']); exit; }
require_once __DIR__ . '/../core/GuideService.php';

if ($method === 'POST' && $path === '/api/guide/ask') {
    $text = trim((string) ($in['text'] ?? ''));
    if ($text === '') { echo json_encode(['ok' => false, 'msg' => '说点什么吧（如：我要发货）']); exit; }
    echo json_encode(GuideService::guide($text), JSON_UNESCAPED_UNICODE);
    exit;
}
if ($method === 'GET' && $path === '/api/guide/scenes') {
    echo json_encode(['ok' => true, 'rows' => GuideService::sceneList()], JSON_UNESCAPED_UNICODE);
    exit;
}
