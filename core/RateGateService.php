<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🚦 RateGateService · 只读查询限流闸（2026-12-03）
 * ============================================================================
 * 为什么：外部集成文章点第二条坑——「只读不等于无限查询，不加限流，用户一句提问
 *   触发批量查询，很容易拖垮 ERP、CRM 业务系统」。平台本有 rate_limit 表
 *   (ip/path/minute_bucket/req_count) 与 Config，但只被 ChartAiService 用过，
 *   只读查询链路（/api/ask、/api/mcp）一直裸奔。
 * 做法：把 ChartAiService 的分钟桶范式抽成本服务，限定「主语 × 路径 × 每分钟」。
 * 铁律：① 配额走 sys_config（一切皆可配置；0 或未配置 = 不限，默认不拦）
 *       ② 闸自身故障 fail-open，但**如实留痕**（闸失灵也是被审计对象）
 *       ③ 拒绝必须显式（429 + retry_after），**绝不静默返回空结果**
 *          —— 静默返回空 = 又一种"仪表撒谎"
 *       ④ 只写 rate_limit，不写业务表
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class RateGateService
{
    /** 配置键前缀：rate:<scope>:<pathKey>；兜底 rate:<scope>:default */
    public static function limitFor(string $scope, string $pathKey, int $default = 60): int
    {
        try {
            require_once __DIR__ . '/Config.php';
            $v = Config::get('rate:' . $scope . ':' . $pathKey, null);
            if ($v === null) { $v = Config::get('rate:' . $scope . ':default', null); }
            if ($v === null) { return $default; }
            return max(0, (int) $v);
        } catch (Throwable $e) { return $default; }
    }

    /**
     * 检查并计数。放行返回 ['ok'=>true,'used'=>n,'limit'=>n]；拒绝返回 ['ok'=>false,...]。
     * @param string $pathKey 逻辑路径键（如 ask / mcp / query），用于配额隔离与审计
     * @param string $subject 主语（用户优先，匿名回落 IP）；本服务只做"每分钟"粒度
     */
    public static function allow(string $pathKey, string $subject, int $limitPerMin): array
    {
        if ($limitPerMin <= 0) { return ['ok' => true, 'used' => 0, 'limit' => 0, 'note' => '未配置配额=不限']; }
        $bucket = date('Y-m-d H:i');
        $key = 'read:' . $pathKey . ':' . mb_substr($subject !== '' ? $subject : 'anon', 0, 40);
        try {
            $pdo = Database::pdo();
            $st = $pdo->prepare("SELECT COALESCE(SUM(req_count),0) FROM rate_limit WHERE path=? AND minute_bucket=?");
            $st->execute([$key, $bucket]);
            $used = (int) $st->fetchColumn();
            if ($used >= $limitPerMin) {
                return ['ok' => false, 'used' => $used, 'limit' => $limitPerMin,
                    'retry_after' => 60 - (int) date('s'),
                    'error' => '查询过快：已超「' . $limitPerMin . ' 次/分钟」上限，请稍后再试（限流是为了保护业务库，不是故障）'];
            }
            $up = $pdo->prepare('UPDATE rate_limit SET req_count = req_count + 1 WHERE path=? AND minute_bucket=?');
            $up->execute([$key, $bucket]);
            if ($up->rowCount() === 0) {
                $pdo->prepare('INSERT INTO rate_limit (ip, path, minute_bucket, req_count) VALUES (?,?,?,1)')
                    ->execute([(string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), $key, $bucket]);
            }
            return ['ok' => true, 'used' => $used + 1, 'limit' => $limitPerMin];
        } catch (Throwable $e) {
            /* fail-open：闸坏了不能把业务也弄坏；但必须留痕，便于审计"闸失灵" */
            try {
                require_once __DIR__ . '/OpLogService.php';
                OpLogService::log('update', 'rate_limit', 0, '只读限流闸异常（fail-open）：' . $pathKey . ' · ' . $e->getMessage(), ['module' => 'rate:gate']);
            } catch (Throwable $e2) {}
            return ['ok' => true, 'used' => 0, 'limit' => $limitPerMin, 'degraded' => true, 'note' => '闸异常，已放行并留痕'];
        }
    }

    /** 一键接线：从会话取主语（用户→IP），返回 null=放行；数组=拒绝（路由直接 json_out 它） */
    public static function guard(string $pathKey, ?array $user, ?int $overrideLimit = null): ?array
    {
        $limit = $overrideLimit ?? self::limitFor('read', $pathKey, 60);
        $subject = (string) ($user['username'] ?? '');
        if ($subject === '') { $subject = (string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'); }
        $r = self::allow($pathKey, $subject, $limit);
        if (!empty($r['ok'])) { return null; }
        return ['ok' => false, 'code' => 'RATE_LIMITED', 'message' => $r['error'],
            'retry_after' => $r['retry_after'] ?? 60, 'limit' => $r['limit'] ?? 0, 'used' => $r['used'] ?? 0];
    }

    /** 当前分钟各键用量（排障/验收用） */
    public static function stats(int $top = 15): array
    {
        $pdo = Database::pdo();
        $b = date('Y-m-d H:i');
        $st = $pdo->prepare("SELECT path, SUM(req_count) c FROM rate_limit WHERE minute_bucket=? GROUP BY path ORDER BY c DESC LIMIT " . max(1, $top));
        $st->execute([$b]);
        return ['bucket' => $b, 'rows' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** 清理历史桶（默认保留 7 天），返回删除行数 */
    public static function sweep(int $keepDays = 7): int
    {
        $pdo = Database::pdo();
        $cut = date('Y-m-d H:i', time() - max(1, $keepDays) * 86400);
        $st = $pdo->prepare("DELETE FROM rate_limit WHERE minute_bucket < ?");
        $st->execute([$cut]);
        return $st->rowCount();
    }
}
