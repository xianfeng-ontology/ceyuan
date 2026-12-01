<?php
/* ---------------- 🔍 向量检索 API（VectorService · 语义搜索） ---------------- */
require_once __DIR__ . '/../core/VectorService.php';
require_once __DIR__ . '/../core/KbService.php';

if ($path === '/api/vector/search' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $q = trim((string) ($_GET['q'] ?? ''));
    $top = max(1, min(20, (int) ($_GET['top'] ?? 5)));
    if ($q === '') { json_out(['ok' => false, 'error' => ['code' => 'EMPTY', 'message' => '请输入查询']]); }
    $r = VectorService::search($q, $top);
    json_out(['ok' => true] + $r);
}

if ($path === '/api/vector/index' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可索引']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $docId = (int) ($d['doc_id'] ?? 0);
    if ($docId <= 0) { json_out(['ok' => false, 'error' => ['code' => 'BAD', 'message' => 'doc_id 必填']]); }
    json_out(VectorService::index($docId));
}

/* 2026-11-30：批量补索引 / 全量重建（管理员）
   默认只处理未索引文档；force=1 全量重建（内容变更后使用）。
   外部 embedding 端点受出域闸门保护，未授权时走本地哈希并在结果中标注 embed_method。 */
if ($path === '/api/vector/index-pending' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可索引']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $limit = max(1, min(200, (int) ($d['limit'] ?? 50)));
    json_out(VectorService::indexPending($limit, false));
}

if ($path === '/api/vector/reindex' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可重建索引']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $limit = max(1, min(200, (int) ($d['limit'] ?? 200)));
    json_out(VectorService::indexPending($limit, true));
}

/* 2026-11-30 P2-⑦：增量检查点总览 / 存量一次性回填（幂等） */
if ($path === '/api/vector/checkpoint' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true] + VectorService::checkpointStats());
}

if ($path === '/api/vector/checkpoint' && $method === 'POST') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) { json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可回填检查点']]); }
    require_once __DIR__ . '/../core/KbIncrementService.php';
    json_out(['ok' => true] + KbIncrementService::bootstrap());
}
