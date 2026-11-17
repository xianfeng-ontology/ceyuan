<?php
/**
 * 任务域 API（P0 第一刀，2026-11-06）
 * ------------------------------------------------------------------
 * 依据：员工客户端平台-产品架构-v1 §3.3 / §4（统一客户端契约）
 * 端点（全部走登录会话；首个 P0 里程碑不引入 OIDC）：
 *   POST /api/task/create     {kind,title,biz_type,biz_id,biz_no,owner,origin_msg,idem_key?}
 *   GET  /api/task/mine       ?status=&limit=
 *   GET  /api/task/get        ?id=
 *   POST /api/task/status     {id,to,idem_key?}
 *   POST /api/task/confirm    {task_id,decision(accept|edit|reject),diff?,comment?,idem_key?}
 *   POST /api/task/artifact   {task_id,kind,ref,sha256?,idem_key?}
 *   GET  /api/task/ping       → 协议版本与状态机（客户端能力协商用）
 */
require_once __DIR__ . '/../core/TaskService.php';

if ($path === '/api/task/ping' && $method === 'GET') {
    json_out(['ok' => true, 'proto_ver' => 1, 'min_proto' => 1,
        'statuses' => TaskService::STATUSES,
        'transitions' => ['open' => ['doing', 'wait_confirm', 'cancelled'],
            'doing' => ['wait_confirm', 'done', 'failed', 'cancelled'],
            'wait_confirm' => ['done', 'doing', 'failed', 'cancelled'],
            'failed' => ['doing', 'cancelled'], 'done' => [], 'cancelled' => []]]);
}

if ($path === '/api/task/create' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    if (empty($d['owner'])) $d['owner'] = (string)($me['username'] ?? '');
    if (empty($d['trace_id'])) $d['trace_id'] = bin2hex(random_bytes(8));
    $r = TaskService::create($d, (string)($me['username'] ?? ''));
    json_out($r + ['trace_id' => $d['trace_id']]);
}

if ($path === '/api/task/mine' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $status = (string)($_GET['status'] ?? '');
    $limit = (int)($_GET['limit'] ?? 50);
    $rows = TaskService::mine((string)($me['username'] ?? ''), $status, $limit);
    json_out(['ok' => true, 'count' => count($rows), 'tasks' => $rows]);
}

if ($path === '/api/task/get' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = TaskService::detail((string)($_GET['id'] ?? ''));
    if (!$d) { json_out(['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => '任务不存在']]); }
    json_out(['ok' => true] + $d);
}

if ($path === '/api/task/status' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(TaskService::transition((string)($d['id'] ?? ''), (string)($d['to'] ?? ''), (string)($me['username'] ?? ''), (string)($d['idem_key'] ?? '')));
}

if ($path === '/api/task/confirm' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(TaskService::confirm($d, (string)($me['username'] ?? '')));
}

if ($path === '/api/task/artifact' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(TaskService::attach($d, (string)($me['username'] ?? '')));
}
