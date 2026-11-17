<?php
/**
 * CrossSso — 跨服务器引擎互信（SSO 票据 + HMAC 签名 API 通道）
 * ============================================================================
 * 背景：智味与策元原先单机多端口运行（8082 / 8083），现拆分到两台服务器，
 *       仅保留 80 / 443。服务端到服务端的 API 调用不能再靠「同一台机器的
 *       回环地址 + 同目录里一份共享密钥」建立信任。
 *
 * 网络分区（2026-11-12）：服务端到服务端的数据交互只走 10.2.0.0/24 数据通信
 * 专网（[internal]），浏览器入口 / 门户 iframe / SSO 票据跳转只走 10.2.64.0/24
 * 对外发布网段（[public]）。两类地址绝不能混用，专网 IP 不下发浏览器。
 *
 * 本类提供：
 *   · 系统外配置读取（D:/wnmp/config/cross-sso.ini，env XF_CROSS_SSO_CONFIG 可覆盖）
 *   · 双通道基址解析（internal / public，split / local 两种模式，一键回退单机）
 *   · 入站签名来源网段约束（对外发布网段不接受引擎签名）
 *   · 出站请求：TLS 双向信任校验 + HMAC-SHA256 签名（含 from/to/ts/nonce/actor）
 *   · 入站校验：签名、时间窗、受众、对端身份、一次性 nonce（防重放）
 *   · SSO 登录票据：HMAC 签名、一次性 jti、本地账号二次校验由路由层完成
 *
 * 兼容：
 *   · 出站同时下发既有 X-Sig-* 头（EngineAuth 原格式），因此两端**既有**
 *     签名端点零改动即可继续工作；密钥统一由外部配置注入 config/engines.php。
 *   · 配置缺失 / enabled=0 ⇒ 一切回退到单机时代的行为（本类不改变任何既有 ACL）。
 *
 * 安全口径：
 *   · 密钥、地址、CA 路径全部来自系统外 ini，代码里不写死运行参数；
 *   · 票据只证明「身份来自可信对端」，目标引擎仍按自己的 portal_users / 角色
 *     建会话，不新建账号、不提权；
 *   · 签名头只在服务端之间流转，绝不下发浏览器。
 */
if (class_exists('CrossSso', false)) { return; }

final class CrossSso
{
    private const VERSION = '1';

    /** @var array<string,mixed>|null */
    private static ?array $cfg = null;
    private static ?string $configFile = null;

    /* ------------------------------------------------------------------ *
     * 配置
     * ------------------------------------------------------------------ */

    /** 查找系统外 ini：env 优先，其次从 core/ 向上逐级找 config/cross-sso.ini */
    public static function configFile(): string
    {
        if (self::$configFile !== null) return self::$configFile;
        $env = getenv('XF_CROSS_SSO_CONFIG');
        if (is_string($env) && $env !== '' && is_file($env)) {
            return self::$configFile = $env;
        }
        $dir = __DIR__;
        for ($i = 0; $i < 6; $i++) {
            $dir = dirname($dir);
            $f = $dir . '/config/cross-sso.ini';
            if (is_file($f)) return self::$configFile = $f;
        }
        return self::$configFile = '';
    }

    /** @return array<string,mixed> */
    public static function cfg(): array
    {
        if (self::$cfg === null) {
            $f = self::configFile();
            $parsed = $f !== '' ? @parse_ini_file($f, true, INI_SCANNER_RAW) : false;
            self::$cfg = is_array($parsed) ? $parsed : [];
        }
        return self::$cfg;
    }

    private static function val(string $section, string $key, string $default = ''): string
    {
        $c = self::cfg();
        $v = $c[$section][$key] ?? null;
        return is_scalar($v) ? (string) $v : $default;
    }

    private static function intVal(string $section, string $key, int $default): int
    {
        $v = (int) self::val($section, $key, (string) $default);
        return $v > 0 ? $v : $default;
    }

    public static function enabled(): bool
    {
        return self::val('cluster', 'enabled', '0') === '1' && self::secret() !== '';
    }

    public static function mode(): string
    {
        return strtolower(self::val('cluster', 'mode', 'local')) === 'split' ? 'split' : 'local';
    }

    public static function self(): string
    {
        return self::val('node', 'self', '');
    }

    public static function selfBase(): string
    {
        return rtrim(self::val('node', 'base_url', ''), '/');
    }

    /** 本节点在数据专网上的地址（跨服务器回调本机时使用） */
    public static function selfInternalBase(): string
    {
        if (self::enabled() && self::mode() === 'split') {
            $b = self::val('internal', self::self(), '');
            if ($b !== '') return rtrim($b, '/');
            $b = self::val('node', 'internal_base', '');
            if ($b !== '') return rtrim($b, '/');
        }
        $b = self::val('local', self::self(), '');
        return $b !== '' ? rtrim($b, '/') : '';
    }

    public static function secret(): string
    {
        return self::val('cluster', 'secret', '');
    }

    public static function previousSecret(): string
    {
        return self::val('cluster', 'previous_secret', '');
    }

    public static function keyVersion(): string
    {
        return self::val('cluster', 'key_version', '1');
    }

    public static function ttl(): int          { return self::intVal('cluster', 'ttl', 120); }
    public static function skew(): int         { return self::intVal('cluster', 'skew', 30); }
    public static function ticketTtl(): int    { return self::intVal('cluster', 'ticket_ttl', 60); }
    public static function timeout(): int      { return self::intVal('tls', 'timeout', 8); }
    public static function connectTimeout(): int { return self::intVal('tls', 'connect_timeout', 4); }

    public static function caBundle(): string  { return self::val('tls', 'ca_bundle', ''); }
    public static function verifyPeer(): bool  { return self::val('tls', 'verify_peer', '1') === '1'; }
    public static function verifyHost(): bool  { return self::val('tls', 'verify_host', '1') === '1'; }
    public static function endpointReady(): bool
    {
        return self::enabled() && self::val('sso', 'endpoint_ready', '0') === '1';
    }

    /* ------------------------------------------------------------------ *
     * 双通道地址解析（2026-11-12 网络分区）
     *   internal : 服务端到服务端，只走 10.2.0.0/24 数据通信专网
     *   public   : 浏览器 / iframe / SSO 跳转，只走 10.2.64.0/24 对外网段
     *   地址全部来自系统外 ini，代码里不写死任何网段或主机。
     * ------------------------------------------------------------------ */

    private static function section(): string
    {
        if (!self::enabled()) return 'legacy';
        return self::mode() === 'split' ? 'split' : 'local';
    }

    /** 按通道取基址；专用表缺失时逐级回退到旧配置，绝不擅自拼接外部地址 */
    private static function channelBase(string $peer, string $channel): string
    {
        $sec = self::section();
        if ($sec === 'split') {
            $b = self::val($channel, $peer, '');
            if ($b !== '') return rtrim($b, '/');
        }
        foreach ([$sec, 'legacy'] as $s) {
            $b = self::val($s, $peer, '');
            if ($b !== '') return rtrim($b, '/');
        }
        return '';
    }

    /** 服务端内部基址：跨服务器数据交互一律经此，禁止下发浏览器 */
    public static function internalBase(string $peer): string
    {
        if ($peer === self::self()) {
            $b = self::selfInternalBase();
            if ($b !== '') return $b;
        }
        return self::channelBase($peer, 'internal');
    }

    /** 浏览器可见基址：门户 APP / iframe / SSO 票据跳转 */
    public static function publicBase(string $peer): string
    {
        if ($peer === self::self()) {
            $b = self::selfBase();
            if ($b !== '') return $b;
        }
        return self::channelBase($peer, 'public');
    }

    /** 兼容既有调用：peerBase / base 一律指服务端内部通道 */
    public static function peerBase(string $peer): string
    {
        return self::internalBase($peer);
    }

    /**
     * 供既有代码直接替换硬编码地址使用。ini 完全缺失时给出拆分前的单机默认值，
     * 保证「删掉配置文件」也能回到旧行为，不会把系统调用打到空地址上。
     */
    public static function base(string $peer): string
    {
        $b = self::internalBase($peer);
        if ($b !== '') return $b;
        $fallback = ['zhiwei' => 'http://127.0.0.1:8082', 'ceyuan' => 'http://127.0.0.1:8083'];
        return $fallback[$peer] ?? '';
    }

    /** 某对端所有可接受的同源基址（票据 redirect 归一化用） */
    public static function basesFor(string $peer): array
    {
        $out = [];
        foreach (['internal', 'public', 'split', 'local', 'legacy'] as $s) {
            $b = self::val($s, $peer, '');
            if ($b !== '') $out[] = rtrim($b, '/');
        }
        if ($peer === self::self()) {
            foreach ([self::selfInternalBase(), self::selfBase()] as $b) {
                if ($b !== '') $out[] = $b;
            }
        }
        return array_values(array_unique($out));
    }

    /** 已注册的对端标识（用于入站校验，禁止任意主机冒充） */
    public static function peers(): array
    {
        $out = [];
        foreach (['internal', 'public', 'split', 'local', 'legacy'] as $sec) {
            $rows = self::cfg()[$sec] ?? [];
            if (!is_array($rows)) continue;
            foreach ($rows as $k => $v) { if ($k !== self::self() && $v !== '') $out[$k] = true; }
        }
        return array_keys($out);
    }

    /* ------------------------------------------------------------------ *
     * 出站：签名 + TLS 校验
     * ------------------------------------------------------------------ */

    /**
     * 生成签名头。同时下发新 X-XF-* 与既有 X-Sig-*（旧端点零改动即可验签）。
     * @param array<string,mixed>|null $user 当前登录用户（仅作身份断言，不用于授权）
     * @return array<string,string>
     */
    public static function headers(string $method, string $path, string $body, string $peer, ?array $user = null): array
    {
        $secret = self::secret();
        $ts = time();
        $legacyNonce = bin2hex(random_bytes(12));
        $nonce = bin2hex(random_bytes(12));
        $actor = (string) ($user['username'] ?? '');
        $m = strtoupper($method);
        $bodyHash = hash('sha256', $body);

        // 既有 EngineAuth 格式（config/engines.php 的密钥已统一取自本 ini）
        $legacySign = hash_hmac('sha256', $ts . '|' . $legacyNonce . '|' . $m . '|' . $path . '|' . $bodyHash, $secret);

        // 新格式：绑定 from / to / key version / actor，跨服务器可追溯
        $canonical = implode('|', [
            self::VERSION, self::self(), $peer, $ts, $nonce, self::keyVersion(),
            $m, $path, $bodyHash, $actor,
        ]);

        return [
            'X-Sig-Ts'    => (string) $ts,
            'X-Sig-Nonce' => $legacyNonce,
            'X-Sig-Sign'  => $legacySign,
            'X-XF-Ver'    => self::VERSION,
            'X-XF-From'   => self::self(),
            'X-XF-To'     => $peer,
            'X-XF-Ts'     => (string) $ts,
            'X-XF-Nonce'  => $nonce,
            'X-XF-Key'    => self::keyVersion(),
            'X-XF-Actor'  => $actor,
            'X-XF-Sign'   => hash_hmac('sha256', $canonical, $secret),
        ];
    }

    /**
     * 向对端发起签名请求（服务端到服务端）。
     * @return array{ok:bool,status:int,body:string,json:mixed,error:string,ms:int,url:string}
     */
    public static function request(string $peer, string $path, array $query = [], ?string $body = null,
                                   string $method = 'GET', ?array $user = null, ?int $timeout = null): array
    {
        $base = self::internalBase($peer);   // 服务端数据交互一律走专网通道
        if ($base === '') return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null,
                                  'error' => 'cross-sso: no peer base configured', 'ms' => 0, 'url' => ''];
        /* 签名只覆盖纯路径；若调用方把 query 拼在 path 上，拆出来合并，避免签名不一致 */
        $qpos = strpos($path, '?');
        if ($qpos !== false) {
            $extra = [];
            parse_str(substr($path, $qpos + 1), $extra);
            $query = array_merge($extra, $query);
            $path = substr($path, 0, $qpos);
        }
        if ($path === '' || $path[0] !== '/') $path = '/' . $path;
        $url = $base . $path . ($query ? '?' . http_build_query($query) : '');
        $m = strtoupper($method);
        $bodyStr = $body ?? '';
        $h = [];
        foreach (self::headers($m, $path, $bodyStr, $peer, $user) as $k => $v) { $h[] = $k . ': ' . $v; }
        $h[] = 'Accept: application/json';
        if ($body !== null) $h[] = 'Content-Type: application/json';

        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST  => $m,
            CURLOPT_HTTPHEADER     => $h,
            CURLOPT_TIMEOUT        => $timeout ?? self::timeout(),
            CURLOPT_CONNECTTIMEOUT => self::connectTimeout(),
            CURLOPT_NOPROXY        => '*',          // 绕开机器级 http_proxy，避免内网请求被代理
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => self::verifyPeer(),
            CURLOPT_SSL_VERIFYHOST => self::verifyHost() ? 2 : 0,
        ];
        $ca = self::caBundle();
        if ($ca !== '' && is_file($ca)) $opts[CURLOPT_CAINFO] = $ca;
        if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $bodyStr;
        curl_setopt_array($ch, $opts);

        $t0 = microtime(true);
        $raw = curl_exec($ch);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = $raw === false ? (string) curl_error($ch) : '';
        // PHP 8.5 起 curl_close() 已废弃且无实际作用，不调用（避免 Deprecated 输出污染响应）
        unset($ch);
        $json = $raw !== false ? json_decode((string) $raw, true) : null;
        return [
            'ok'     => $raw !== false && $status >= 200 && $status < 300,
            'status' => $status,
            'body'   => $raw === false ? '' : (string) $raw,
            'json'   => $json,
            'error'  => $err,
            'ms'     => $ms,
            'url'    => $url,
        ];
    }

    /* ------------------------------------------------------------------ *
     * 入站：验签 + 防重放
     * ------------------------------------------------------------------ */

    /** @return array<string,string> 归一化后的请求头（小写键） */
    public static function headerBag(?array $headers = null): array
    {
        $src = $headers;
        if ($src === null) {
            $src = function_exists('getallheaders') ? getallheaders() : [];
            if (!is_array($src)) $src = [];
            if (!$src) {
                foreach ($_SERVER as $k => $v) {
                    if (str_starts_with($k, 'HTTP_')) {
                        $src[str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($k, 5)))))] = $v;
                    }
                }
            }
        }
        $out = [];
        foreach ($src as $k => $v) { $out[strtolower((string) $k)] = is_array($v) ? '' : (string) $v; }
        return $out;
    }

    /**
     * 校验入站请求。新头存在走强校验；否则回退既有 EngineAuth（单机/旧客户端）。
     * @return array{ok:bool,from:string,actor:string,mode:string,reason:string}
     */
    public static function verify(string $method, string $path, string $body = '', ?array $headers = null): array
    {
        $h = self::headerBag($headers);
        $fail = static fn (string $why): array => ['ok' => false, 'from' => '', 'actor' => '', 'mode' => 'signed', 'reason' => $why];

        if (($h['x-xf-sign'] ?? '') !== '' && self::enabled()) {
            $ver  = (string) ($h['x-xf-ver'] ?? '');
            $from = (string) ($h['x-xf-from'] ?? '');
            $to   = (string) ($h['x-xf-to'] ?? '');
            $ts   = (int) ($h['x-xf-ts'] ?? 0);
            $nonce = (string) ($h['x-xf-nonce'] ?? '');
            $key  = (string) ($h['x-xf-key'] ?? '');
            $actor = (string) ($h['x-xf-actor'] ?? '');
            $sign = (string) ($h['x-xf-sign'] ?? '');

            if ($ver !== self::VERSION) return $fail('version');
            if ($from === '' || !in_array($from, self::peers(), true)) return $fail('unknown_peer');
            if ($to !== self::self()) return $fail('audience');
            if ($key !== self::keyVersion()) return $fail('key_version');
            if ($ts <= 0 || abs(time() - $ts) > (self::ttl() + self::skew())) return $fail('timestamp');
            if ($nonce === '') return $fail('nonce');

            $canonical = implode('|', [
                self::VERSION, $from, $to, $ts, $nonce, $key,
                strtoupper($method), $path, hash('sha256', $body), $actor,
            ]);
            $matched = false;
            foreach ([self::secret(), self::previousSecret()] as $s) {
                if ($s !== '' && hash_equals(hash_hmac('sha256', $canonical, $s), $sign)) { $matched = true; break; }
            }
            if (!$matched) return $fail('signature');
            /* 网络分区强约束：引擎签名只允许来自数据专网 / 管理内网 / 回环。
               对外发布网段是浏览器入口，不接受服务端签名（浏览器走一次性票据）。 */
            if (!self::sourceAllowed()) return $fail('source_net');
            if (!self::nonceOnce('req:' . $from . ':' . $nonce)) return $fail('replay');
            return ['ok' => true, 'from' => $from, 'actor' => $actor, 'mode' => 'signed', 'reason' => ''];
        }

        // 回退：既有 EngineAuth 签名（本地/旧客户端），行为与改造前一致
        if (!class_exists('EngineAuth', false) && is_file(__DIR__ . '/EngineAuth.php')) {
            require_once __DIR__ . '/EngineAuth.php';
        }
        $ok = class_exists('EngineAuth', false)
            ? EngineAuth::verify($method, $path, $body, $headers ?? self::headerBag())
            : false;
        return ['ok' => $ok, 'from' => $ok ? 'legacy' : '', 'actor' => '',
                'mode' => 'legacy', 'reason' => $ok ? '' : 'legacy_verify_failed'];
    }

    /** 签名请求的来源是否落在允许的内网网段（配置开关，默认强制开启） */
    public static function sourceAllowed(?string $ip = null): bool
    {
        if (self::val('acl', 'enforce_internal', '1') !== '1') return true;
        $ip = $ip ?? (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($ip === '') return false;
        if (stripos($ip, '::ffff:') === 0) $ip = substr($ip, 7);   // IPv4-mapped IPv6 归一
        $nets = explode(',', self::val('acl', 'internal_nets',
            '10.2.0.0/24,10.2.16.0/24,127.0.0.1/32,::1/128'));
        foreach ($nets as $net) {
            $net = trim($net);
            if ($net === '') continue;
            if (strpos($net, '/') === false) $net .= (strpos($net, ':') === false ? '/32' : '/128');
            if (self::cidrMatch($ip, $net)) return true;
        }
        return false;
    }

    /** IPv4 / IPv6 CIDR 匹配（inet_pton 逐字节比较，不依赖外部扩展） */
    private static function cidrMatch(string $ip, string $cidr): bool
    {
        [$sub, $bits] = array_pad(explode('/', $cidr, 2), 2, '');
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($sub);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) return false;
        $bits = max(0, min((int) $bits, strlen($ipBin) * 8));
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) return false;
        if ($rem > 0) {
            $mask = (0xFF << (8 - $rem)) & 0xFF;
            if ((ord($ipBin[$bytes]) & $mask) !== (ord($subBin[$bytes]) & $mask)) return false;
        }
        return true;
    }

    /** 一次性 nonce：文件原子创建，独立于数据库，两端各自维护 */
    public static function nonceOnce(string $nonce): bool
    {
        $ca = self::caBundle();
        $dir = $ca !== '' ? dirname($ca) . '/cross-sso-nonces' : sys_get_temp_dir() . '/xf-cross-sso-nonces';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if (!is_dir($dir) || !is_writable($dir)) return false; // 存储不可用 ⇒ 拒绝，不放宽
        $file = $dir . '/' . hash('sha256', $nonce) . '.nonce';
        $fh = @fopen($file, 'x');
        if ($fh === false) return false; // 已存在 = 重放
        fwrite($fh, (string) time());
        fclose($fh);
        if (mt_rand(1, 20) === 1) {
            $expire = time() - max(600, (self::ttl() + self::skew()) * 2);
            foreach (glob($dir . '/*.nonce') ?: [] as $f) {
                if (@filemtime($f) < $expire) @unlink($f);
            }
        }
        return true;
    }

    /* ------------------------------------------------------------------ *
     * SSO 登录票据
     * ------------------------------------------------------------------ */

    /** 签发用户票据（只证明身份，目标引擎仍按自己的账号/角色建会话） */
    public static function issueTicket(string $peer, array $user, string $redirect): string
    {
        $redirect = self::normalizeRedirect($peer, $redirect);
        $p = [
            'v'        => self::VERSION,
            'iss'      => self::self(),
            'aud'      => $peer,
            'sub'      => (string) ($user['username'] ?? ''),
            'display'  => (string) ($user['display'] ?? $user['username'] ?? ''),
            'role'     => (string) ($user['role'] ?? ''),
            'iat'      => time(),
            'exp'      => time() + self::ticketTtl(),
            'jti'      => bin2hex(random_bytes(12)),
            'redirect' => $redirect,
        ];
        $b64 = rtrim(strtr(base64_encode(json_encode($p, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
        return $b64 . '.' . hash_hmac('sha256', $b64, self::secret());
    }

    /** @return array<string,mixed>|null */
    public static function verifyTicket(string $ticket): ?array
    {
        $parts = explode('.', $ticket, 2);
        if (count($parts) !== 2 || !self::enabled()) return null;
        [$b64, $sig] = $parts;
        if ($b64 === '' || $sig === '') return null;
        $ok = false;
        foreach ([self::secret(), self::previousSecret()] as $s) {
            if ($s !== '' && hash_equals(hash_hmac('sha256', $b64, $s), $sig)) { $ok = true; break; }
        }
        if (!$ok) return null;
        $p = json_decode((string) base64_decode(strtr($b64, '-_', '+/')), true);
        if (!is_array($p)) return null;
        if (($p['v'] ?? '') !== self::VERSION) return null;
        if (($p['aud'] ?? '') !== self::self()) return null;
        $iss = (string) ($p['iss'] ?? '');
        if ($iss === '' || $iss === self::self() || !in_array($iss, self::peers(), true)) return null;
        $now = time();
        if ((int) ($p['exp'] ?? 0) <= $now) return null;
        if ((int) ($p['iat'] ?? 0) < $now - (self::ticketTtl() + self::skew())) return null;
        if (!self::safeRedirect((string) ($p['redirect'] ?? '/'))) return null;
        if (!self::nonceOnce('ticket:' . $iss . ':' . (string) ($p['jti'] ?? ''))) return null;
        return $p;
    }

    /**
     * 把 portal 传来的目标地址规整为「本引擎站内相对路径」：
     *   · 绝对地址仅当与对端基址同源时才保留其 path/query，否则回退 '/'；
     *   · 从根上杜绝开放重定向（票据里永远不携带外部站点）。
     */
    private static function normalizeRedirect(string $peer, string $r): string
    {
        $r = trim($r);
        if ($r === '') return '/';
        if (preg_match('#^https?://#i', $r) === 1) {
            $u = parse_url($r);
            /* 门户可能传对外入口或专网入口的绝对地址，两者都算同源；
               其余任何站点一律归一化到 '/'，杜绝开放重定向。 */
            $uHost = strtolower((string) ($u['host'] ?? ''));
            $uPort = (int) ($u['port'] ?? (($u['scheme'] ?? 'http') === 'https' ? 443 : 80));
            $same = false;
            foreach (self::basesFor($peer) as $base) {
                $b = parse_url($base);
                if (!is_array($b)) continue;
                if ($uHost === strtolower((string) ($b['host'] ?? ''))
                    && $uPort === (int) ($b['port'] ?? (($b['scheme'] ?? 'http') === 'https' ? 443 : 80))) {
                    $same = true; break;
                }
            }
            if (!$same) return '/';
            $path = (string) ($u['path'] ?? '/');
            if ($path === '' || $path[0] !== '/') $path = '/' . $path;
            if (isset($u['query']) && $u['query'] !== '') $path .= '?' . $u['query'];
            $r = $path;
        }
        return self::safeRedirect($r) ? $r : '/';
    }

    /** 只允许站内相对路径，禁止 // 与协议相对 URL（开放重定向防护） */
    public static function safeRedirect(string $r): bool
    {
        if ($r === '' || $r[0] !== '/' || str_starts_with($r, '//')) return false;
        if (preg_match('/[\r\n\\\\]/', $r) === 1) return false;
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $r) === 1) return false;
        return true;
    }

    public static function ssoLoginUrl(string $peer, string $ticket, string $redirect): string
    {
        /* 票据由浏览器跳转消费，必须用对外发布入口，不能下发数据专网 IP */
        return self::publicBase($peer) . '/api/v1/sso/login?ticket=' . rawurlencode($ticket)
             . '&redirect=' . rawurlencode(self::normalizeRedirect($peer, $redirect));
    }

    /** 诊断信息（不含密钥明文），供 /api/cross-sso/status 与联调使用 */
    public static function diagnostics(): array
    {
        $ca = self::caBundle();
        $internal = []; $public = [];
        foreach (self::peers() as $p) {
            $internal[$p] = self::internalBase($p);
            $public[$p]   = self::publicBase($p);
        }
        return [
            'enabled'       => self::enabled(),
            'mode'          => self::mode(),
            'self'          => self::self(),
            'self_base'     => self::selfBase(),
            'self_internal' => self::selfInternalBase(),
            'peers'         => $internal,          // 兼容旧字段：服务端内部通道
            'peers_internal'=> $internal,
            'peers_public'  => $public,
            'key_version'   => self::keyVersion(),
            'secret_fp'     => self::secret() !== '' ? substr(hash('sha256', self::secret()), 0, 12) : '',
            'ttl'           => self::ttl(),
            'ticket_ttl'    => self::ticketTtl(),
            'tls'           => ['ca_bundle' => $ca, 'exists' => $ca !== '' && is_file($ca),
                                'verify_peer' => self::verifyPeer(), 'verify_host' => self::verifyHost()],
            'acl'           => ['enforce_internal' => self::val('acl', 'enforce_internal', '1') === '1',
                                'internal_nets' => self::val('acl', 'internal_nets', ''),
                                'remote_addr' => (string) ($_SERVER['REMOTE_ADDR'] ?? '')],
            'sso_endpoint'  => self::endpointReady(),
            'config_file'   => self::configFile(),
        ];
    }
}
