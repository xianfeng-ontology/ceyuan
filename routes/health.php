<?php
/* ---------------- 健康巡检（web 红绿灯） ---------------- */
if ($path === '/api/health' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    $checks = [];
    /* 2026-11-11 拆分部署：对外仅保留 80 / 443，移除拆分前的 8080/8082/8083/8442/8443 探测；
       跨服务器连通性改由 SSO 签名体检端点判定（不再是裸 HTTP 探活）。 */
    $ports = [
        ['name' => 'nginx HTTPS (:443)', 'port' => 443],
        ['name' => 'nginx HTTP (:80)', 'port' => 80],
    ];
    foreach ($ports as $p) {
        $sock = @fsockopen('127.0.0.1', (int) $p['port'], $errno, $errstr, 1.5);
        $checks[] = ['name' => $p['name'], 'ok' => (bool) $sock, 'type' => 'port'];
        if ($sock) {
            fclose($sock);
        }
    }
    require_once __DIR__ . '/../core/CrossSsoApi.php';
    $r = CrossSsoApi::call('zhiwei', CrossSso::base('zhiwei'), '/api/cross-sso/ping', [], null, 'GET', $me, 5);
    $checks[] = ['name' => '智味 SSO 签名互访 /ping',
                 'ok' => $r['ok'] && !empty($r['json']['ok']), 'type' => 'api'];
    $fail = count(array_filter($checks, fn ($c) => !$c['ok']));
    json_out(['ok' => $fail === 0, 'fail' => $fail, 'checks' => $checks]);
}
