<?php
/**
 * 回退与停止 API（第3件，2026-12-03）
 *   GET  /api/undo/list                 可回退清单
 *   GET  /api/undo/preview?id=          预览：会把什么改回什么
 *   POST /api/undo/apply                 {id}
 *   GET  /api/kill/list                 开关清单
 *   POST /api/kill/set                   {scope,ref,active,reason}
 */
require_once __DIR__ . '/../core/UndoService.php';
require_once __DIR__ . '/../core/KillSwitchService.php';

if ($path === '/api/undo/list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $rows = UndoService::listOpen((int)($_GET['limit'] ?? 20));
    json_out(['ok' => true, 'count' => count($rows), 'ops' => $rows]);
}

if ($path === '/api/undo/preview' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(UndoService::preview((int)($_GET['id'] ?? 0)));
}

if ($path === '/api/undo/apply' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(UndoService::apply((int)($d['id'] ?? 0), (string)($me['username'] ?? '')));
}

if ($path === '/api/kill/list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $rows = KillSwitchService::all();
    json_out(['ok' => true, 'count' => count($rows), 'switches' => $rows,
        'hit_now' => KillSwitchService::hit(null, 0)]);
}

if ($path === '/api/kill/set' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $roles = (array)($me['roles'] ?? [$me['role'] ?? '']);
    if (!array_intersect($roles, ['admin', 'developer'])) {
        json_out(['ok' => false, 'error' => '仅管理员/开发者可操作停止开关', 'code' => 'FORBIDDEN']);
    }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(KillSwitchService::set((string)($d['scope'] ?? 'global'), (string)($d['ref'] ?? ''),
        !empty($d['active']), (string)($d['reason'] ?? ''), (string)($me['username'] ?? '')));
}
