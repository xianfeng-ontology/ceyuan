<?php
/**
 * 证据层 API（S2，2026-11-30）
 * ------------------------------------------------------------------
 * GET  /api/evidence/search?q=&limit=        关键词检索（FTS5 trigram，降级 LIKE）
 * POST /api/evidence/anchor                  {subject, chunk_id, quote}  quote 必须逐字存在
 * GET  /api/evidence/anchors?subject=        某主体的全部证据（含原文与出处）
 * POST /api/evidence/verify                  {anchor_id}  校验引用是否仍在原文中
 * POST /api/evidence/answer                  {subject, anchor_ids[], text}  无锚 ⇒ 拒
 * GET  /api/evidence/stale?chunk_id=         反查：该块被哪些主体引用（S3 预备）
 */
require_once __DIR__ . '/../core/EvidenceService.php';

if ($path === '/api/evidence/search' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    /* 🔒 第4件：以**会话用户**为提问者，可选 on_behalf_of（代问）⇒ 取交集 */
    json_out(EvidenceService::search((string)($_GET['q'] ?? ''), (int)($_GET['limit'] ?? 10),
        (string)($me['username'] ?? ''), isset($_GET['on_behalf_of']) ? (string)$_GET['on_behalf_of'] : null));
}

if ($path === '/api/evidence/anchor' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(EvidenceService::addAnchor((string)($d['subject'] ?? ''), (int)($d['chunk_id'] ?? 0),
        (string)($d['quote'] ?? ''), (string)($me['username'] ?? '')));
}

if ($path === '/api/evidence/anchors' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $subject = (string)($_GET['subject'] ?? '');
    if ($subject === '') { json_out(['ok' => false, 'error' => 'subject 必填']); }
    $rows = EvidenceService::anchorsOf($subject);
    json_out(['ok' => true, 'subject' => $subject, 'count' => count($rows), 'anchors' => $rows]);
}

if ($path === '/api/evidence/verify' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(EvidenceService::verify((int)($d['anchor_id'] ?? 0)));
}

if ($path === '/api/evidence/answer' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(EvidenceService::answer((string)($d['subject'] ?? ''), (array)($d['anchor_ids'] ?? []),
        (string)($d['text'] ?? ''), (string)($me['username'] ?? '')));
}

if ($path === '/api/evidence/stale' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $cid = (int)($_GET['chunk_id'] ?? 0);
    if ($cid <= 0) { json_out(['ok' => false, 'error' => 'chunk_id 必填']); }
    json_out(['ok' => true, 'chunk_id' => $cid, 'subjects' => EvidenceService::staleByChunk($cid)]);
}
