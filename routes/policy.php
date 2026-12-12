<?php
/**
 * 动作四象限 API（第2件，2026-12-03）
 *   GET  /api/policy/action?scope=action&ref=flow_auto_approve   单个动作的象限判定
 *   GET  /api/policy/list                                        全量清单
 *   POST /api/policy/set                                         {scope,ref,auto_verifiable,recoverable,verify_method,rollback_method,sample_rate,note}
 *
 * 🪪 Agent 任务级身份（补丁④，2026-12-03）
 *   POST /api/agent-token/issue   {agent_code,task_id,scope:[],ttl}   签发（明文只回一次）
 *   POST /api/agent-token/verify  {token,need}                        校验（fail-closed）
 *   POST /api/agent-token/revoke  {token_id | task_id}                回收（任务结束必调）
 *   GET  /api/agent-token/stats                                       现状（含 leaked_unrevoked）
 */
require_once __DIR__ . '/../core/ActionPolicyService.php';
require_once __DIR__ . '/../core/AgentTokenService.php';

if ($path === '/api/policy/action' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $scope = (string)($_GET['scope'] ?? 'action');
    $ref = (string)($_GET['ref'] ?? '');
    if ($ref === '') { json_out(['ok' => false, 'error' => 'ref 必填']); }
    json_out(['ok' => true] + ActionPolicyService::assess($scope, $ref));
}

if ($path === '/api/policy/list' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $rows = ActionPolicyService::all();
    json_out(['ok' => true, 'count' => count($rows), 'actions' => $rows]);
}

if ($path === '/api/policy/set' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $roles = (array)($me['roles'] ?? [$me['role'] ?? '']);
    if (!array_intersect($roles, ['admin', 'developer'])) {
        json_out(['ok' => false, 'error' => '仅管理员/开发者可改动作策略', 'code' => 'FORBIDDEN']);
    }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $v = array_key_exists('auto_verifiable', $d) && $d['auto_verifiable'] !== null ? (int)$d['auto_verifiable'] : null;
    $r = array_key_exists('recoverable', $d) && $d['recoverable'] !== null ? (int)$d['recoverable'] : null;
    $d['by'] = (string)($me['username'] ?? '');
    json_out(ActionPolicyService::set((string)($d['scope'] ?? 'action'), (string)($d['ref'] ?? ''), $v, $r, $d));
}

/* ───────── 🪪 Agent 任务级身份 ───────── */
if ($path === '/api/agent-token/issue' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $scope = $d['scope'] ?? [];
    $scope = is_array($scope) ? $scope : array_filter(array_map('trim', explode(',', (string) $scope)));
    json_out(AgentTokenService::issue(
        (string) ($d['agent_code'] ?? ''),
        (string) ($d['task_id'] ?? ''),
        $scope,
        (string) ($me['username'] ?? ''),
        (int) ($d['ttl'] ?? AgentTokenService::TTL_DEFAULT)
    ));
}

if ($path === '/api/agent-token/verify' && $method === 'POST') {
    /* 校验按令牌自身有效性判断，不要求登录会话（跨引擎校验场景）；成功即计数 */
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    json_out(AgentTokenService::verify((string) ($d['token'] ?? ''), (string) ($d['need'] ?? '')));
}

if ($path === '/api/agent-token/revoke' && $method === 'POST') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    $d = json_decode(file_get_contents('php://input'), true) ?: [];
    $by = (string) ($me['username'] ?? '');
    if (!empty($d['token_id'])) {
        json_out(['ok' => AgentTokenService::revoke((int) $d['token_id'], $by)]);
    }
    if (!empty($d['task_id'])) {
        json_out(['ok' => true, 'revoked' => AgentTokenService::revokeByTask((string) $d['task_id'], $by)]);
    }
    json_out(['ok' => false, 'error' => 'token_id 或 task_id 必填']);
}

if ($path === '/api/agent-token/stats' && $method === 'GET') {
    $me = currentUser();
    if (!$me) { json_out(['ok' => false, 'error' => ['code' => 'NOAUTH']]); }
    json_out(['ok' => true] + AgentTokenService::stats());
}
