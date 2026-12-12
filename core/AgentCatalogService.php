<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🗂 AgentCatalogService · Agent 目录与生命周期（外部文章第 131 行 · 2026-12-09）
 * ============================================================================
 * 依据：文章「集中 Agent 目录」要求——统一注册表 + 版本控制 + 生命周期跟踪
 *   （草稿→测试→批准→弃用）+ 使用遥测。我方实测：agent_defs 27 条**全部 enabled=1、
 *   params 全空**，无版本、无状态机 ⇒ 谁在用、谁没过审、谁该退役，查不出来。
 * 设计：**不改表结构**（走既有 `params` JSON 列，一切皆可配置）——
 *   params.lifecycle = draft | test | approved | deprecated（缺省按 approved，兼容存量）
 *   params.version   = 整数（每次状态变更 +1）
 * 状态机（单向可回退，但每步留痕）：draft → test → approved → deprecated
 *                                   approved ⇄ deprecated（可恢复）
 * 铁律：弃用（deprecated）的 Agent **不参与编排/不被调用**；判定一处定义，多处复用。
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class AgentCatalogService
{
    public const STATES = ['draft', 'test', 'approved', 'deprecated'];
    public const DEFAULT_STATE = 'approved';   /* 存量 27 条现状都在用 ⇒ 缺省按已批准，不臆断为草稿 */

    /** 允许的迁移（from => [to...]） */
    private const TRANSITIONS = [
        'draft'      => ['test', 'deprecated'],
        'test'       => ['approved', 'draft', 'deprecated'],
        'approved'   => ['deprecated', 'test'],
        'deprecated' => ['approved'],           /* 退役可恢复（留痕） */
    ];

    /** SQL 片段：只取"可运行"的 Agent（enabled=1 且未弃用）。各处 SQL 直接拼在 WHERE 后。 */
    public static function runnableSql(string $alias = ''): string
    {
        $p = $alias !== '' ? $alias . '.' : '';
        return "{$p}enabled=1 AND COALESCE(json_extract({$p}params,'$.lifecycle'),'" . self::DEFAULT_STATE . "')<>'deprecated'";
    }

    /** 取状态（缺省 approved，兼容无 params 的存量） */
    public static function stateOf(string $code): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT code, name, enabled, COALESCE(params, "{}") pj FROM agent_defs WHERE code=?');
        $st->execute([$code]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return ['ok' => false, 'error' => 'Agent 不存在：' . $code]; }
        $p = json_decode((string) $r['pj'], true) ?: [];
        return ['ok' => true, 'code' => (string) $r['code'], 'name' => (string) $r['name'],
            'enabled' => (int) $r['enabled'],
            'lifecycle' => (string) ($p['lifecycle'] ?? self::DEFAULT_STATE),
            'version' => (int) ($p['version'] ?? 1),
            'updated_at' => (string) ($p['lifecycle_updated_at'] ?? '')];
    }

    /** 是否可被编排调用（enabled + 非弃用） */
    public static function isRunnable(string $code): bool
    {
        $s = self::stateOf($code);
        return !empty($s['ok']) && (int) $s['enabled'] === 1 && $s['lifecycle'] !== 'deprecated';
    }

    /**
     * 状态迁移（校验状态机 + 版本自增 + 留痕 op_log）。
     * @return array{ok:bool,code?:string,from?:string,to?:string,version?:int,error?:string}
     */
    public static function setLifecycle(string $code, string $to, string $by = '', string $note = ''): array
    {
        $to = strtolower(trim($to));
        if (!in_array($to, self::STATES, true)) { return ['ok' => false, 'error' => '非法状态：' . $to . '（可选 ' . implode('/', self::STATES) . '）']; }
        $cur = self::stateOf($code);
        if (empty($cur['ok'])) { return ['ok' => false, 'error' => $cur['error']]; }
        $from = $cur['lifecycle'];
        if ($from === $to) { return ['ok' => true, 'code' => $code, 'from' => $from, 'to' => $to, 'version' => $cur['version'], 'note' => '状态未变']; }
        $allowed = self::TRANSITIONS[$from] ?? [];
        if (!in_array($to, $allowed, true)) {
            return ['ok' => false, 'error' => '状态机不允许：' . $from . ' → ' . $to . '（允许：' . (implode('/', $allowed) ?: '无') . '）'];
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT COALESCE(params,"{}") pj FROM agent_defs WHERE code=?');
        $st->execute([$code]);
        $p = json_decode((string) $st->fetchColumn(), true) ?: [];
        $ver = (int) ($p['version'] ?? 1) + 1;
        $p['lifecycle'] = $to;
        $p['version'] = $ver;
        $p['lifecycle_updated_at'] = date('Y-m-d H:i:s');
        $p['lifecycle_updated_by'] = $by;
        $pdo->prepare('UPDATE agent_defs SET params=?, updated_at=? WHERE code=?')
            ->execute([json_encode($p, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $code]);
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('update', 'agent_defs', 0, "Agent 生命周期：{$code} {$from} → {$to}（v{$ver}）" . ($note !== '' ? ' · ' . $note : ''), ['module' => 'agent:lifecycle']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'code' => $code, 'from' => $from, 'to' => $to, 'version' => $ver];
    }

    /** 目录清单（默认只列可运行的；$withAll=true 含弃用） */
    public static function list(bool $withAll = false): array
    {
        $pdo = Database::pdo();
        $sql = "SELECT code, name, domain, owner, COALESCE(accept_metric,'') am, enabled, COALESCE(params,'{}') pj FROM agent_defs";
        if (!$withAll) { $sql .= ' WHERE ' . self::runnableSql(); }
        $sql .= ' ORDER BY domain, id';
        $out = [];
        foreach ($pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $p = json_decode((string) $r['pj'], true) ?: [];
            $out[] = ['code' => $r['code'], 'name' => $r['name'], 'domain' => $r['domain'],
                'owner' => $r['owner'], 'accept_metric' => $r['am'], 'enabled' => (int) $r['enabled'],
                'lifecycle' => (string) ($p['lifecycle'] ?? self::DEFAULT_STATE),
                'version' => (int) ($p['version'] ?? 1)];
        }
        return $out;
    }

    /** 目录统计（按状态计数，给验收用） */
    public static function stats(): array
    {
        $all = self::list(true);
        $by = [];
        foreach ($all as $a) { $by[$a['lifecycle']] = ($by[$a['lifecycle']] ?? 0) + 1; }
        $run = count(array_filter($all, fn($a) => $a['enabled'] === 1 && $a['lifecycle'] !== 'deprecated'));
        return ['total' => count($all), 'runnable' => $run, 'by_lifecycle' => $by];
    }
}
