<?php
/**
 * CrossSsoApi — 策元侧「跨服务器取智味数据」统一出站闸（2026-11-11 拆分部署）
 * ============================================================================
 * 背景：拆分前 ceyuan 与 zhiwei 同机，各应用各自 curl 到 127.0.0.1:8082 或
 *       干脆模拟账号登录拿 session。拆分到两台服务器后，这些链路要么打到
 *       本机不存在的端口，要么把 admin 口令硬编码在代码里、依赖验证码与
 *       设备指纹，既不安全也不可靠。
 *
 * 本类只做一件事：把「服务端到服务端的 API 调用」统一收敛到
 *   · 拆分模式：CrossSso 签名通道（系统外 ini 注入基址 + CA 校验 +
 *               X-XF-* 强签名含 from/to/actor + 一次性 nonce 防重放 +
 *               兼容 X-Sig-* 旧格式，对端既有验签端点零改动）
 *   · 单机模式：原 EngineAuth 签名 + 原回环基址（行为逐字不变）
 *
 * 配置：[api] allow 为可选路径白名单（前缀匹配），未配置则不额外限制；
 *       /api/cross-sso/*、/api/v1/sso/* 为内置互信端点，始终豁免。
 * 口径：不新建账号、不提权、不改变对端既有 ACL；密钥/地址不写死在代码中。
 */
/* 依赖必须先加载：顶层类会被 PHP 提前绑定（early binding），
   若把守卫放在 require 之前，守卫命中即 return，CrossSso 反而没加载。 */
require_once __DIR__ . '/CrossSso.php';
if (class_exists('CrossSsoApi', false)) { return; }

final class CrossSsoApi
{
    /** 仅「互信开启 + split 模式 + 目标确为对端」时走签名通道 */
    public static function active(string $peer): bool
    {
        return CrossSso::enabled() && CrossSso::mode() === 'split' && $peer !== CrossSso::self();
    }

    /** 出站路径白名单；未配置 [api] allow 时不额外限制（保持既有行为） */
    public static function allowed(string $path): bool
    {
        if (str_starts_with($path, '/api/cross-sso/') || str_starts_with($path, '/api/v1/sso/')) {
            return true;
        }
        $f = CrossSso::configFile();
        $cfg = $f !== '' ? @parse_ini_file($f, true, INI_SCANNER_RAW) : false;
        $raw = is_array($cfg) ? trim((string) ($cfg['api']['allow'] ?? '')) : '';
        if ($raw === '') return true;
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $prefix) {
            if ($prefix !== '' && str_starts_with($path, $prefix)) return true;
        }
        return false;
    }

    /**
     * 统一出站。$legacyBase 为单机回退时该应用原本使用的基址。
     * @return array{ok:bool,status:int,body:string,json:mixed,error:string,ms:int,url:string}
     */
    public static function call(string $peer, string $legacyBase, string $path, array $query = [],
                                ?string $body = null, string $method = 'GET', ?array $user = null,
                                int $timeout = 10): array
    {
        if (!self::allowed($path)) {
            return ['ok' => false, 'status' => 403, 'body' => '', 'json' => null,
                    'error' => 'cross-sso: api path not allowed', 'ms' => 0, 'url' => ''];
        }
        if (self::active($peer)) {
            return CrossSso::request($peer, $path, $query, $body, $method, $user, $timeout);
        }
        return self::legacy($legacyBase, $path, $query, $body, $method, $timeout);
    }

    /** 单机回退：原 EngineAuth 签名 + 原基址，行为与拆分前一致 */
    private static function legacy(string $base, string $path, array $query, ?string $body,
                                   string $method, int $timeout): array
    {
        if ($base === '') {
            return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null,
                    'error' => 'cross-sso: no legacy base', 'ms' => 0, 'url' => ''];
        }
        $m = strtoupper($method);
        $bodyStr = $body ?? '';
        $url = rtrim($base, '/') . $path . ($query ? '?' . http_build_query($query) : '');
        $h = ['Accept: application/json'];
        if ($body !== null) $h[] = 'Content-Type: application/json';
        if (!class_exists('EngineAuth', false) && is_file(__DIR__ . '/EngineAuth.php')) {
            require_once __DIR__ . '/EngineAuth.php';
        }
        if (class_exists('EngineAuth', false)) {
            foreach (EngineAuth::signHeaders($m, $path, $bodyStr) as $k => $v) { $h[] = $k . ': ' . $v; }
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_CUSTOMREQUEST   => $m,
            CURLOPT_HTTPHEADER      => $h,
            CURLOPT_TIMEOUT         => $timeout,
            CURLOPT_CONNECTTIMEOUT  => 4,
            CURLOPT_NOPROXY         => '*',
            CURLOPT_FOLLOWLOCATION  => false,
        ]);
        if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyStr);
        $t0 = microtime(true);
        $raw = curl_exec($ch);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $raw === false ? (string) curl_error($ch) : '';
        unset($ch);
        return [
            'ok'     => $raw !== false && $status >= 200 && $status < 300,
            'status' => $status,
            'body'   => $raw === false ? '' : (string) $raw,
            'json'   => $raw !== false ? json_decode((string) $raw, true) : null,
            'error'  => $err, 'ms' => $ms, 'url' => $url,
        ];
    }
}
