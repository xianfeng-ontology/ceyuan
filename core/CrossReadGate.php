<?php
/**
 * CrossReadGate — 跨引擎只读页通道（平台底座能力 · B.10.8 登记）
 * ============================================================================
 * 定位（老路 2026-09-17 方案三）：**让策元的能力被其他引擎"嵌入只读查看"，而不是各自重造一份。**
 *   例：鲜锋 iframe 嵌策元「本体中心」⇒ 界面与策元一致、数据同源、零漂移（落在宪法纠正 #1207 上）。
 *
 * 🔒 安全口径（老路 2026-09-17 三裁 · 违反即事故）：
 *   ① **签名仅引擎间**（后端到后端）—— **签名绝不下发浏览器**；
 *   ② **只放公共只读内容** —— 不做行级过滤（这些页是通用语义内容，无行级敏感数据）；
 *   ③ **留痕只记首次/异常**（不逐次刷痕）。
 *
 * 🔑 机制（一句话）：
 *   带【合法 EngineAuth 签名】+ 命中【只读白名单】 ⇒ 以「只读态」放行该页；
 *   **其余一切情况行为零变化**（无签名 → 交回原 session 登录闸，与改动前完全一致）。
 *
 * ⚠️ 调用位置要求：**必须放在 `session_start()` 之前**（沿用 index.php C-1 pretty-path 的既有范式）
 *    —— 目标页自身会 session_start()，本闸若在之后调用会引发"二次 start"告警。
 *
 * 用法（在 index.php 顶部）：
 *   require_once __DIR__ . '/core/CrossReadGate.php';
 *   CrossReadGate::dispatchIfCrossRead();   // 命中则渲染并 exit；未命中则直接返回（零副作用）
 *
 * 只读态如何被页面感知：
 *   通过常量 `CROSS_READ_MODE`（true=本次是跨引擎只读访问）+ 请求头 `X-Cross-Read-From`（来源引擎名）。
 *   S2 阶段各白名单页据此隐藏"新建/编辑/删除"入口。
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class CrossReadGate`（平台级治本）。 */
if (class_exists('CrossReadGate', false)) { return; }


final class CrossReadGate
{
    /** 只读态标记：页面用 defined('CROSS_READ_MODE') && CROSS_READ_MODE 判断 */
    public const FLAG = 'CROSS_READ_MODE';

    private static array $cfg = [];
    private static bool $loaded = false;

    private static function cfg(): array
    {
        if (self::$loaded) { return self::$cfg; }
        self::$loaded = true;
        try {
            $f = dirname(__DIR__, 1) . '/config/engines.php';
            self::$cfg = is_file($f) ? (array) (require $f) : [];
        } catch (Throwable $e) {
            self::$cfg = [];
        }
        return self::$cfg;
    }

    /** 只读白名单（键=对外路径，值=页文件）。默认空 ⇒ 谁都不许 */
    public static function whitelist(): array
    {
        $w = self::cfg()['cross_read_pages'] ?? [];
        return is_array($w) ? $w : [];
    }

    /** 当前请求路径（末尾斜杠归一） */
    private static function currentPath(): string
    {
        $p = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        return rtrim($p, '/') === '' ? '/' : rtrim($p, '/');
    }

    /** 判定：本次请求是否"跨引擎只读"（命中白名单 + 验签通过） */
    public static function isCrossRead(): bool
    {
        $w = self::whitelist();
        if (!$w) { return false; }                                   /* 白名单空 ⇒ 直接不介入 */
        $path = self::currentPath();
        if (!isset($w[$path])) { return false; }                     /* 非白名单页 ⇒ 不介入 */
        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') { return false; }  /* 只读通道仅 GET */

        try {
            require_once __DIR__ . '/EngineAuth.php';
            /* 取签名头（Apache/nginx 常见两种取法都兼容） */
            $headers = [];
            foreach ($_SERVER as $k => $v) {
                if (str_starts_with($k, 'HTTP_X_SIG_')) {
                    $headers[str_replace('_', '-', substr($k, 5))] = $v;
                }
            }
            if (!$headers) { return false; }
            return EngineAuth::verify('GET', $path, '', $headers);
        } catch (Throwable $e) {
            return false;                                            /* 验签异常 ⇒ 一律不介入（fail-safe） */
        }
    }

    /**
     * 🆕 供【页面】调用的只读态判定（方案三 S2 各页接此 · 承接法 C）
     *
     * 典型用法（把页面原有的登录闸改成一行）：
     *   改前：if (!$user) { header('Location: /login'); exit; }
     *   改后：if (!CrossReadGate::isReadOnly() && !$user) { header('Location: /login'); exit; }
     *
     * 🔒 安全论证：只读态**不产生任何登录态**（不写 $_SESSION），仅表示"本次请求是跨引擎只读访问"。
     *     因此页面里凡依赖"已登录用户"的写操作分支，在只读态下**依然拿不到用户** ⇒ 天然不执行。
     *     另由本闸在入口强制 **仅 GET**（见 isCrossRead），非 GET 直接 403。
     */
    public static function isReadOnly(): bool
    {
        return defined(self::FLAG) && constant(self::FLAG) === true;
    }

    /**
     * 入口分流：命中则渲染该页并 exit；未命中则**直接返回**（调用方继续原有逻辑，行为零变化）。
     * @return void  仅"未命中"时返回；命中时已 exit
     */
    public static function dispatchIfCrossRead(): void
    {
        $w = self::whitelist();
        $path = self::currentPath();

        /* 🔒 安全兜底（先于放行判定）：白名单页上的**非 GET** 请求一律 403（只读通道不接受写） */
        if ($w && isset($w[$path]) && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'GET') {
            self::log('异常：只读通道收到非 GET 请求', $path, 'method:' . (string) ($_SERVER['REQUEST_METHOD'] ?? ''));
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo '只读通道仅支持 GET';
            exit;
        }

        if (!self::isCrossRead()) { return; }
        $file = (string) ($w[$path] ?? '');
        $abs = dirname(__DIR__, 1) . '/' . ltrim($file, '/');
        if ($file === '' || !is_file($abs)) {
            self::log('异常：白名单页文件缺失', $path, 'missing:' . $file);
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo '只读通道配置错误：页文件不存在';
            exit;
        }

        /* 标记只读态（页面据此隐藏编辑入口 · S2 落地） */
        if (!defined(self::FLAG)) { define(self::FLAG, true); }
        $_SERVER['X_CROSS_READ_FROM'] = self::fromEngine();

        /* 留痕（老路裁 Q3：只记首次/异常） */
        self::log('跨引擎只读放行', $path, 'file:' . $file);

        /* 渲染目标页（该页自身会 session_start()；本闸在其之前） */
        require $abs;
        exit;
    }

    /** 来源引擎名（请求头 X-Cross-From；仅作留痕与调试，**不参与鉴权判定**） */
    public static function fromEngine(): string
    {
        $v = (string) ($_SERVER['HTTP_X_CROSS_FROM'] ?? '');
        return preg_replace('/[^a-zA-Z0-9_\-]/', '', $v) ?: 'unknown';
    }

    /**
     * 留痕（承 BL-2 留痕纪律）
     * 策略来自 config: cross_read_log = first | always | off（默认 first）
     *   first  = 同「来源引擎+页」当日只记第一条（不刷痕）；**异常一律记**
     *   always = 每次都记；off = 不记
     */
    private static function log(string $what, string $path, string $detail = ''): void
    {
        try {
            $mode = (string) (self::cfg()['cross_read_log'] ?? 'first');
            $isError = str_starts_with($what, '异常');
            if ($mode === 'off' && !$isError) { return; }

            require_once __DIR__ . '/Database.php';
            require_once __DIR__ . '/OpLogService.php';
            $from = self::fromEngine();
            $pdo = Database::pdo();

            if ($mode === 'first' && !$isError) {
                /* 当日同「来源+页」是否已记过 */
                $st = $pdo->prepare("SELECT COUNT(*) FROM operation_log WHERE module='cross:read' AND detail LIKE ? AND created_at >= date('now','localtime')");
                $st->execute(['%' . $from . '%' . $path . '%']);
                if ((int) $st->fetchColumn() > 0) { return; }
            }
            OpLogService::log('read', 'cross_read', 0,
                $what . '（来源 ' . $from . ' → ' . $path . '）' . ($detail !== '' ? ' · ' . $detail : ''),
                ['module' => 'cross:read']);
        } catch (Throwable $e) {
            /* 留痕失败绝不阻断读取（承既有纪律） */
        }
    }
}
