<?php
/**
 * 权限交集 API（第4件，2026-12-03）
 *   GET  /api/ai/scope?user=&on_behalf_of=     作用域诊断（谁、什么模式、交集授权面）
 *   GET  /api/ai/acl?doc_id=                   单份文档可见性判定（含原因）
 *   POST /api/ai/acl/set                       {doc_id,visibility,owner,allow_users[]}
 */
require_once __DIR__ . '/../core/AiScopeService.php';

if ($path === '/api/ai/scope' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $asker = (string)($_GET['user'] ?? ($me['username'] ?? ''));
    $ob = isset($_GET['on_behalf_of']) && $_GET['on_behalf_of'] !== '' ? (string)$_GET['on_behalf_of'] : null;
    json_out(['ok' => true] + AiScopeService::resolve($asker, $ob));
}

if ($path === '/api/ai/acl' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $asker = (string)($_GET['user'] ?? ($me['username'] ?? ''));
    $ob = isset($_GET['on_behalf_of']) && $_GET['on_behalf_of'] !== '' ? (string)$_GET['on_behalf_of'] : null;
    $scope = AiScopeService::resolve($asker, $ob);
    [$ok, $why] = AiScopeService::canSee($scope, (int)($_GET['doc_id'] ?? 0));
    json_out(['ok' => true, 'visible' => $ok, 'why' => $why, 'scope' => ['mode' => $scope['mode'], 'reason' => $scope['reason']]]);
}

if ($path === '/api/ai/acl/set' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $roles = (array)($me['roles'] ?? [$me['role'] ?? '']);
    if (!array_intersect($roles, ['admin', 'developer'])) {
        json_out(['ok' => false, 'error' => '仅管理员/开发者可改数据权限', 'code' => 'FORBIDDEN']);
    }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $docId = (int)($d['doc_id'] ?? 0);
    $vis = (string)($d['visibility'] ?? '');
    if ($docId <= 0 || !in_array($vis, AiScopeService::VIS, true)) {
        json_out(['ok' => false, 'error' => 'doc_id 必填，visibility ∈ ' . implode('|', AiScopeService::VIS)]);
    }
    $pdo = Database::pdo();
    $pdo->prepare('INSERT INTO kb_acl (doc_id,visibility,owner,allow_users,updated_by,updated_at) VALUES (?,?,?,?,?,?)
                   ON CONFLICT(doc_id) DO UPDATE SET visibility=excluded.visibility, owner=excluded.owner,
                     allow_users=excluded.allow_users, updated_by=excluded.updated_by, updated_at=excluded.updated_at')
        ->execute([$docId, $vis, (string)($d['owner'] ?? ''),
            json_encode(array_values((array)($d['allow_users'] ?? [])), JSON_UNESCAPED_UNICODE),
            (string)($me['username'] ?? ''), date('Y-m-d H:i:s')]);
    json_out(['ok' => true, 'doc_id' => $docId, 'visibility' => $vis]);
}
