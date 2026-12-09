<?php
/* ============================================================
 * AgentProfileService · 数字员工数据层（P0-5 · 2026-10-16 · 基如山位）
 * - 解析绑定串 agent:code@engine（无 @ = 本地，P0-3 兼容）
 * - remoteAgentList / remoteAgentRun：EngineAuth 签名直调对侧（只读/run 两个动作共用一份调用逻辑）
 * - 引擎白名单 ceyuan|zhiwei（铸实/灵萃建成后再扩）
 * ============================================================ */
if (class_exists('AgentProfileService', false)) { return; }

class AgentProfileService
{
    public const ENGINES = ['ceyuan' => 8083, 'zhiwei' => 8082];

    /** 解析绑定串 → ['code'=>, 'engine'=>, 'local'=>bool]；非法引擎当本地（降级不炸） */
    public static function parseBind(string $codeWithEngine): array
    {
        $code = $codeWithEngine;
        $engine = 'ceyuan';
        if (preg_match('/^([^@]+)@(ceyuan|zhiwei)$/', $codeWithEngine, $m)) {
            $code = $m[1];
            $engine = $m[2];
        }
        return ['code' => $code, 'engine' => $engine, 'local' => $engine === 'ceyuan'];
    }

    /** 签名 POST 对侧端点（内部共用）；失败返回 null */
    public static function remoteCall(string $engine, string $path, array $payload, int $timeout = 120): ?array
    {
        if (!isset(self::ENGINES[$engine]) || $engine === 'ceyuan') { return null; }   /* 本地不走远端 */
        $port = self::ENGINES[$engine];
        /* 2026-11-11 拆分部署：基址由 cross-sso.ini 注入，不再打本机 8082。
           保留 EngineAuth + OBO 双签（对端 /api/agent/run 既有验签口径不变），
           仅附加 X-XF-* 强签名头用于跨服务器身份追溯与升级验签。 */
        require_once __DIR__ . '/CrossSso.php';
        $split = CrossSso::enabled() && CrossSso::mode() === 'split';
        $base  = $split ? CrossSso::peerBase($engine) : 'http://127.0.0.1:' . $port;
        if ($base === '') { return null; }
        require_once __DIR__ . '/EngineAuth.php';
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type: application/json'];
        foreach (EngineAuth::signHeaders('POST', $path, $body) as $k => $v) { $headers[] = "$k: $v"; }
        /* K0 OBO（2026-10-26）：跨引擎 AI 调用携带发起人，对侧验签才认 */
        try {
            require_once __DIR__ . '/OboService.php';
            $actor = OboService::current();
            if ($actor !== '' && $actor !== 'system:ai') {
                foreach (OboService::sign($actor) as $k => $v) { $headers[] = "$k: $v"; }
            }
        } catch (Throwable $e) {}
        if ($split) {
            $u = function_exists('currentUser') ? currentUser() : null;
            foreach (CrossSso::headers('POST', $path, $body, $engine, $u) as $k => $v) {
                if (str_starts_with($k, 'X-XF-')) { $headers[] = "$k: $v"; }
            }
        }
        $ch = curl_init($base . $path);
        $opts = [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_NOPROXY => '*'];
        if ($split) {
            $ca = CrossSso::caBundle();
            if ($ca !== '' && is_file($ca)) { $opts[CURLOPT_CAINFO] = $ca; }
            $opts[CURLOPT_SSL_VERIFYPEER] = CrossSso::verifyPeer();
            $opts[CURLOPT_SSL_VERIFYHOST] = CrossSso::verifyHost() ? 2 : 0;
        }
        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($http !== 200) { return null; }
        $j = json_decode((string) $raw, true);
        return (is_array($j) && !empty($j['ok'])) ? $j : null;
    }

    /** 远端员工列表（只读）
     *  2026-11-12 拆分部署：原实现直读同机 D:/wnmp/WWW/zhiwei/data/zhiwei.db，
     *  拆分后策元本机无此文件，且智味线上真源已切 pgsql；改为经 CrossSso 签名
     *  调用智味只读端点 /api/agent/defs（该端点由登录会话或强签名鉴权，不开放写）。
     *  mode=local 时保留原单机只读直连；顺带修掉原 PDO::OPEN_READONLY_PDO
     *  未定义常量（PHP 8 抛 Error，原本靠 catch 降级，行为等价）。 */
    public static function remoteAgentList(string $engine): array
    {
        if ($engine !== 'zhiwei') { return []; }
        require_once __DIR__ . '/CrossSso.php';
        require_once __DIR__ . '/CrossSsoApi.php';
        if (CrossSsoApi::active('zhiwei')) {
            $r = CrossSsoApi::call('zhiwei', 'http://127.0.0.1:8082', '/api/agent/defs',
                [], null, 'GET', function_exists('currentUser') ? currentUser() : null, 10);
            $j = $r['json'];
            return (is_array($j) && !empty($j['ok']) && is_array($j['agents'] ?? null)) ? $j['agents'] : [];
        }
        try {
            $pdo = new PDO('sqlite:file:D:/wnmp/WWW/zhiwei/data/zhiwei.db?mode=ro');
            /* 🗂 2026-12-09：只列可运行 Agent（enabled=1 且未弃用）；跨库同一定义 */
            require_once __DIR__ . '/AgentCatalogService.php';
            return $pdo->query("SELECT code,name,icon,domain,role,knowledge_domain FROM agent_defs WHERE " . AgentCatalogService::runnableSql() . " ORDER BY domain,id")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) { return []; }
    }

    /** 远端员工执行（run 语义走签名 HTTP——对侧 /api/agent/run 支持 EngineAuth 双通道，P0-2 实测） */
    public static function remoteAgentRun(string $engine, string $code, string $message): ?array
    {
        return self::remoteCall($engine, '/api/agent/run', ['agent' => $code, 'message' => $message], 210);
    }
}
