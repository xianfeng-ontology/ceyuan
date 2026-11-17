<?php
/**
 * 跨服务器引擎互信路由（智味 / 策元两端共用同一份文件）
 *   GET  /api/v1/sso/login        SSO 票据消费 → 按本引擎账号建会话 → 302 到目标页
 *   GET  /api/cross-sso/ping      只接受对端签名请求，用于互信连通体检
 *   GET  /api/cross-sso/status    登录用户或对端签名可读：配置与两端连通概览
 *   GET  /api/cross-sso/probe     管理员：主动签名探测所有对端
 *
 * 访问控制口径：
 *   · 票据只证明「身份来自已注册的对端」；本引擎必须按自己的 portal_users
 *     查到同名且启用中的账号，角色也取自本引擎 user_roles / sys_roles；
 *     查不到即 403，绝不自动建号、绝不采信票据里的 role。
 *   · 签名校验失败一律 401，不降级放行。
 */
require_once __DIR__ . '/../core/CrossSso.php';

/* ---------------------------------------------------------------- 签名体检 */
if ($path === '/api/cross-sso/ping' && $method === 'GET') {
    $v = CrossSso::verify('GET', $path, '');
    if (!$v['ok']) {
        http_response_code(401);
        json_out(['ok' => false, 'error' => ['code' => 'SIG', 'message' => '引擎签名校验失败（' . $v['reason'] . '）']]);
    }
    json_out(['ok' => true, 'self' => CrossSso::self(), 'from' => $v['from'],
              'actor' => $v['actor'], 'ts' => time(), 'mode' => $v['mode']]);
}

/* ---------------------------------------------------------------- 配置概览 */
if ($path === '/api/cross-sso/status' && $method === 'GET') {
    $me = currentUser();
    $sig = $me ? null : CrossSso::verify('GET', $path, '');
    if (!$me && !$sig['ok']) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    json_out(['ok' => true, 'config' => CrossSso::diagnostics()]);
}

/* ---------------------------------------------------------------- 主动探测 */
if ($path === '/api/cross-sso/probe' && $method === 'GET') {
    $me = currentUser();
    if (!$me || !isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅管理员可执行']]);
    }
    $out = [];
    foreach (CrossSso::peers() as $peer) {
        $r = CrossSso::request($peer, '/api/cross-sso/ping', [], null, 'GET', $me);
        $out[] = [
            'peer'   => $peer,
            'base'   => CrossSso::peerBase($peer),      // 数据专网（服务端签名通道）
            'public' => CrossSso::publicBase($peer),    // 对外发布入口（浏览器）
            'ok'     => $r['ok'] && (bool) ($r['json']['ok'] ?? false),
            'status' => $r['status'],
            'ms'     => $r['ms'],
            'error'  => $r['error'] ?: (is_array($r['json']) ? (string) ($r['json']['error']['message'] ?? '') : ''),
            'reply'  => is_array($r['json']) ? $r['json'] : null,
        ];
    }
    json_out(['ok' => true, 'self' => CrossSso::self(), 'mode' => CrossSso::mode(), 'peers' => $out]);
}

/* ---------------------------------------------------------------- SSO 登录 */
if ($path === '/api/v1/sso/login' && $method === 'GET') {
    $deny = static function (string $title, string $msg, int $code = 401): void {
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><title>' . e($title) . '</title>'
           . '<div style="font:14px/1.8 system-ui;padding:32px;max-width:640px">'
           . '<h2>' . e($title) . '</h2><p>' . e($msg) . '</p>'
           . '<p><a href="/login">返回登录页</a></p></div>';
        exit;
    };

    if (!CrossSso::endpointReady()) {
        $deny('单点登录未启用', '当前引擎的跨服务器 SSO 端点未启用，请在服务器配置 D:/wnmp/config/cross-sso.ini 中开启。', 403);
    }
    $ticket = (string) ($_GET['ticket'] ?? '');
    $p = $ticket !== '' ? CrossSso::verifyTicket($ticket) : null;
    if (!$p) {
        $deny('单点登录票据无效', '票据签名不符、已过期、已被使用或目标引擎不匹配。请回到门户重新打开。');
    }
    $username = (string) ($p['sub'] ?? '');
    if ($username === '') { $deny('单点登录票据无效', '票据缺少用户标识。'); }

    /* 身份落地：只认本引擎已有账号，角色一律取本引擎 ACL */
    try {
        $st = db()->prepare('SELECT * FROM portal_users WHERE username = ?');
        $st->execute([$username]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $ex) {
        $row = false;
    }
    if (!$row) {
        $deny('目标引擎无此账号', '账号「' . $username . '」在本引擎不存在，按既有访问控制拒绝登录；未创建任何账号。', 403);
    }
    $status = strtolower((string) ($row['status'] ?? 'active'));
    if (in_array($status, ['disabled', 'inactive', 'locked', 'suspended', '0'], true)) {
        $deny('账号不可用', '账号「' . $username . '」在本引擎处于非启用状态，拒绝登录。', 403);
    }

    $roleCodes = [(string) ($row['role'] ?? '')];
    try {
        $rr = db()->prepare('SELECT r.code FROM user_roles ur JOIN sys_roles r ON r.id = ur.role_id WHERE ur.user_id = ?');
        $rr->execute([(int) ($row['id'] ?? 0)]);
        foreach ($rr->fetchAll(PDO::FETCH_COLUMN) as $rc) { if ($rc !== '') $roleCodes[] = (string) $rc; }
    } catch (Throwable $ex) { /* 多角色表不可用时沿用主角色 */ }

    $_SESSION = [];
    @session_regenerate_id(true);
    $_SESSION['portal_user'] = [
        'id'       => (int) ($row['id'] ?? 0),
        'username' => (string) ($row['username'] ?? $username),
        'role'     => (string) ($row['role'] ?? ''),
        'roles'    => array_values(array_unique(array_filter($roleCodes))),
        'display'  => (string) (($row['display'] ?? '') !== '' ? $row['display'] : $username),
        'name'     => (string) (($row['display'] ?? '') !== '' ? $row['display'] : $username),
    ];
    $_SESSION['_sg_last'] = time();
    try {
        require_once __DIR__ . '/../core/OpLogService.php';
        OpLogService::log('sso_login', 'portal_users', (int) ($row['id'] ?? 0),
            '跨服务器 SSO 登录（来源引擎 ' . (string) ($p['iss'] ?? '?') . '）', ['module' => 'security']);
    } catch (Throwable $ex) { /* 留痕失败不阻断登录 */ }

    $target = CrossSso::safeRedirect((string) ($p['redirect'] ?? '/')) ? (string) ($p['redirect'] ?? '/') : '/';
    header('Location: ' . $target);
    exit;
}
