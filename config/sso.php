<?php
/**
 * 鲜锋 · Portal SSO 单点登录配置（多服务器 + 多数据库）
 *
 * 2026-11-11 拆分部署改造：
 *   · 引擎基址、共享密钥、票据有效期、端点就绪开关全部来自系统外
 *     D:/wnmp/config/cross-sso.ini（可用 XF_CROSS_SSO_CONFIG 覆盖）；
 *   · 智味 / 策元分属两台服务器，base_url 指向对端的 https 地址；
 *   · 配置缺失时回落到单机时代的地址与默认值，行为不变。
 *
 * 五引擎架构：鲜锋(xianfeng) / 智味(zhiwei) / 策元(ceyuan) /
 *             铸实(zhushi) / 灵萃(lingcui)。后三者当前未部署，仅占位。
 */

require_once __DIR__ . '/../core/CrossSso.php';

$env = static function (string $k, string $d = ''): string {
    $v = getenv($k);
    return $v === false || $v === '' ? $d : $v;
};

$baseOf = static function (string $key, string $fallback): string {
    if ($key === 'zhiwei' || $key === 'ceyuan') {
        /* 引擎注册表 / 票据 URL 是浏览器可见地址，必须取对外发布网段；
           服务端 API 调用另走 CrossSso::internalBase()。 */
        $b = CrossSso::publicBase($key);
        if ($b !== '') return $b;
    }
    return $fallback;
};

$legacySecret = $env('XF_SSO_SECRET', '');
$secret = $legacySecret !== '' ? $legacySecret
        : (CrossSso::enabled() ? CrossSso::secret() : '');

return [
    'enabled' => true,
    'secret'  => $secret,
    'ttl'     => CrossSso::enabled() ? CrossSso::ticketTtl() : 60,
    /* P0-3 fail-closed 闸：端点由 routes/cross_sso.php 实现，只有外部配置
       明确开启（且互信配置生效）才下发 sso_url；否则前端自动直连。 */
    'endpoint_ready' => CrossSso::endpointReady(),

    'engines' => [
        'xianfeng' => [
            'name' => '鲜锋', 'base_url' => $baseOf('xianfeng', 'http://127.0.0.1:8080'),
            'db_type' => 'sqlite', 'db_path' => 'D:/wnmp/WWW/xianfeng/data/xianfeng.db',
            'secret' => $secret,
        ],
        'zhiwei' => [
            'name' => '智味引擎', 'base_url' => $baseOf('zhiwei', 'http://127.0.0.1:8082'),
            'db_type' => 'sqlite', 'db_path' => 'D:/wnmp/WWW/zhiwei/data/zhiwei.db',
            'secret' => $secret,
        ],
        'ceyuan' => [
            'name' => '策元引擎', 'base_url' => $baseOf('ceyuan', 'http://127.0.0.1'),
            'db_type' => 'sqlite', 'db_path' => 'D:/wnmp/WWW/ceyuan/data/ceyuan.db',
            'secret' => $secret,
        ],
        'zhushi' => [
            'name' => '铸实引擎', 'base_url' => $baseOf('zhushi', 'http://127.0.0.1:8084'),
            'db_type' => 'sqlite', 'db_path' => 'D:/wnmp/WWW/zhushi/data/zhushi.db',
            'secret' => $secret, 'reserved' => true,
        ],
        'lingcui' => [
            'name' => '灵萃', 'base_url' => $baseOf('lingcui', 'http://127.0.0.1:8085'),
            'db_type' => 'pgsql', 'db_host' => '127.0.0.1', 'db_port' => 5432,
            'db_name' => 'lingcui_db', 'db_user' => 'lingcui_user', 'db_pass' => '',
            'secret' => $secret, 'reserved' => true,
        ],
    ],
];
