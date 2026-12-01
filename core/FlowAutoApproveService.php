<?php
/* ============================================================
 * FlowAutoApproveService — AI 决策自动审批闸门（2026-12-01）
 *
 * 目标（老路 2026-12-01）：对「AI 建议长期无异常」的节点，可配置让 AI 决策自动审批通过。
 *
 * 🔴 本服务是「放权闸门」而非「放开审批」——五道硬约束：
 *   1. 全局默认关（flow_auto_approve_enabled=false），不配置永远走人工；
 *   2. 节点默认关（白名单为空），只有显式登记的节点才参与判定；
 *   3. red（规则失败）永不自动放行——这是 FlowAgentService T07b 铁律，不因放权而破；
 *   4. 样本门槛 + 一致率门槛（默认 5 条 / 90%），未考完证不放权（复用 OntoService::shadowSummary 口径）；
 *   5. 人工改判即熔断：连续 N 次改判自动摘除节点白名单 + 写 operation_log，可一键回滚。
 *
 * 数据地基 flow_auto_decision：记录每条 AI 建议与人工最终裁决的对照，
 * 让「长期无异常」从口头判断变成可统计、可审计、可证伪的指标。
 *
 * 诚实边界：当前本地库尚无对照样本（试点节点仅 3 次 AI 决策、无结构化裁决字段），
 * 因此即使开启闸门，也会因样本不足而保持人工；台账需随运行自然累积。
 * ============================================================ */
/* 🔒 PHP 8.5 类提前绑定：require 必须放在守卫【之前】，否则本文件被 require_once 时
   类声明先绑定 ⇒ 守卫命中 return ⇒ Database/Config 永远加载不到（EvidenceGraphService 同坑）。 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Config.php';
if (class_exists('FlowAutoApproveService', false)) { return; }

class FlowAutoApproveService
{
    private const K_ENABLED = 'flow_auto_approve_enabled';
    private const K_MIN_SAMPLES = 'flow_auto_approve_min_samples';
    private const K_MIN_RATE = 'flow_auto_approve_min_clean_rate';
    private const K_NODES = 'flow_auto_approve_nodes';
    private const K_BREAK_STREAK = 'flow_auto_approve_break_streak';

    /** 幂等建表 + 幂等配置种子（无副作用重复调用安全） */
    public static function ensureSchema(): array
    {
        $pdo = Database::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS flow_auto_decision (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            instance_id INTEGER NOT NULL,
            node_id INTEGER NOT NULL,
            ai_level TEXT NOT NULL,
            ai_advice TEXT NOT NULL DEFAULT '',
            auto_approved INTEGER NOT NULL DEFAULT 0,
            ai_at TEXT NOT NULL,
            human_action TEXT NOT NULL DEFAULT '',
            human_by TEXT NOT NULL DEFAULT '',
            agreement INTEGER,
            human_at TEXT,
            UNIQUE(instance_id, node_id)
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_fad_node ON flow_auto_decision(node_id, id)");

        $seeds = [
            [self::K_ENABLED,     'false', 'bool',   'AI 决策自动审批总闸（默认关闭）',        'flow', 'true,false', 90],
            [self::K_MIN_SAMPLES, '5',     'int',    '自动审批最小样本数（未考完证不放权）',    'flow', '', 91],
            [self::K_MIN_RATE,    '90',    'int',    '自动审批最低一致率（%）',                'flow', '', 92],
            [self::K_NODES,       '[]',    'json',   '允许自动审批的节点 ID 白名单',           'flow', '', 93],
            [self::K_BREAK_STREAK,'1',     'int',    '连续改判几次即熔断摘除节点',              'flow', '', 94],
        ];
        $st = $pdo->prepare("INSERT OR IGNORE INTO sys_config
            (config_key, config_value, config_type, label, category, options, sort, updated_at, updated_by)
            VALUES (?,?,?,?,?,?,?,?,?)");
        $now = date('Y-m-d H:i:s');
        foreach ($seeds as $s) {
            $st->execute([$s[0], $s[1], $s[2], $s[3], $s[4], $s[5], $s[6], $now, 'system:autoapprove']);
        }
        return ['ok' => true, 'table' => 'flow_auto_decision', 'seeds' => count($seeds)];
    }

    /** 读取全部配置（类型安全，Config 可能返回字符串 JSON） */
    public static function config(): array
    {
        $enabled = Config::get(self::K_ENABLED, false);
        $nodes = Config::get(self::K_NODES, '[]');
        if (!is_array($nodes)) {
            $decoded = json_decode((string) $nodes, true);
            $nodes = is_array($decoded) ? $decoded : [];
        }
        return [
            'enabled'      => ($enabled === true || $enabled === 1 || $enabled === 'true' || $enabled === '1'),
            'min_samples'  => max(1, (int) Config::get(self::K_MIN_SAMPLES, 5)),
            'min_rate'     => max(1, min(100, (int) Config::get(self::K_MIN_RATE, 90))),
            'break_streak' => max(1, (int) Config::get(self::K_BREAK_STREAK, 1)),
            'nodes'        => array_values(array_map('intval', $nodes)),
        ];
    }

    /** 节点是否在白名单 */
    public static function nodeEnabled(int $nodeId): bool
    {
        return in_array($nodeId, self::config()['nodes'], true);
    }

    /** 节点统计：样本数 / 一致数 / 改判数 / 一致率 / 待裁决数 */
    public static function stats(int $nodeId): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT
            COUNT(*) AS n,
            COALESCE(SUM(CASE WHEN agreement=1 THEN 1 ELSE 0 END),0) AS agreed,
            COALESCE(SUM(CASE WHEN agreement=0 THEN 1 ELSE 0 END),0) AS changed,
            COALESCE(SUM(CASE WHEN agreement IS NULL THEN 1 ELSE 0 END),0) AS pending,
            COALESCE(SUM(CASE WHEN auto_approved=1 THEN 1 ELSE 0 END),0) AS auto_count
            FROM flow_auto_decision WHERE node_id=?");
        $st->execute([$nodeId]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $n = (int) ($r['n'] ?? 0);
        $agreed = (int) ($r['agreed'] ?? 0);
        $changed = (int) ($r['changed'] ?? 0);
        $judged = $agreed + $changed;
        return [
            'ok' => true, 'node_id' => $nodeId,
            'samples' => $judged,          // 已裁决样本（用于门槛判定）
            'total' => $n,                 // 含待裁决总数
            'agreed' => $agreed, 'changed' => $changed,
            'pending' => (int) ($r['pending'] ?? 0),
            'auto_count' => (int) ($r['auto_count'] ?? 0),
            'clean_rate' => $judged > 0 ? round($agreed / $judged * 100, 1) : 0.0,
            'definition' => '无异常=人工最终动作与 AI 建议一致；样本以已裁决条数计',
        ];
    }

    /** 资格判定：不满足任一条即保持人工，且给出可证伪的 reason */
    public static function isAutoAllowed(int $nodeId, string $level): array
    {
        self::ensureSchema();
        $cfg = self::config();
        $base = ['ok' => true, 'allowed' => false, 'node_id' => $nodeId, 'level' => $level];
        /* ⚠️ PHP 数组 `+` 保留左侧值，会吞掉右侧 allowed=true —— 必须用 array_merge */
        if (!$cfg['enabled']) { return array_merge($base, ['reason' => 'global_off', 'detail' => '总闸关闭']); }
        if (!$nodeId || !in_array($nodeId, $cfg['nodes'], true)) { return array_merge($base, ['reason' => 'node_not_whitelisted', 'detail' => '节点未登记白名单']); }
        if ($level === 'red') { return array_merge($base, ['reason' => 'red_never_auto', 'detail' => '规则失败永不自动放行（T07b 铁律）']); }
        if (self::isCircuitBroken($nodeId, $cfg['break_streak'])) { return array_merge($base, ['reason' => 'circuit_broken', 'detail' => '连续改判已熔断']); }
        $s = self::stats($nodeId);
        if ((int) $s['samples'] < $cfg['min_samples']) {
            return array_merge($base, ['reason' => 'insufficient_samples',
                'stats' => $s, 'detail' => '已裁决样本 ' . $s['samples'] . ' < 门槛 ' . $cfg['min_samples'] . '（未考完证不放权）']);
        }
        if ((float) $s['clean_rate'] < $cfg['min_rate']) {
            return array_merge($base, ['reason' => 'low_clean_rate',
                'stats' => $s, 'detail' => '一致率 ' . $s['clean_rate'] . '% < 门槛 ' . $cfg['min_rate'] . '%']);
        }
        return array_merge($base, ['allowed' => true, 'reason' => 'qualified', 'stats' => $s,
            'detail' => '样本 ' . $s['samples'] . ' 条 / 一致率 ' . $s['clean_rate'] . '%，达到放权门槛']);
    }

    /** 熔断判定：最近 N 条已裁决全为改判 ⇒ 真异常，必须转人工 */
    private static function isCircuitBroken(int $nodeId, int $streak): bool
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT agreement FROM flow_auto_decision WHERE node_id=? AND agreement IS NOT NULL ORDER BY id DESC LIMIT ' . max(1, min(20, $streak)));
        $st->execute([$nodeId]);
        $rows = $st->fetchAll(PDO::FETCH_COLUMN);
        return count($rows) >= $streak && count(array_filter($rows, fn($v) => (int) $v === 0)) === count($rows);
    }

    /** AI 决策落台账（幂等：同实例同节点只记一次） */
    public static function recordAI(int $iid, int $nodeId, string $level, string $advice, bool $autoApproved): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare('INSERT OR IGNORE INTO flow_auto_decision
            (instance_id, node_id, ai_level, ai_advice, auto_approved, ai_at) VALUES (?,?,?,?,?,?)');
        $st->execute([$iid, $nodeId, $level, mb_substr($advice, 0, 500, 'UTF-8'), $autoApproved ? 1 : 0, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'inserted' => (int) $pdo->query('SELECT changes()')->fetchColumn() > 0];
    }

    /** 人工最终裁决回写台账，计算一致标记；改判触发熔断摘白名单 */
    public static function recordHuman(int $iid, int $nodeId, string $humanAction, string $actor): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, ai_level FROM flow_auto_decision WHERE instance_id=? AND node_id=? ORDER BY id DESC LIMIT 1');
        $st->execute([$iid, $nodeId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return ['ok' => false, 'error' => '未找到该节点的 AI 建议台账（非 agent 节点或 instance 不匹配）']; }

        $ai = (string) ($row['ai_level'] ?? '');
        $aiAction = $ai === 'red' ? 'reject' : 'approve';
        $human = $humanAction === 'reject' ? 'reject' : 'approve';
        $agreement = ($aiAction === $human) ? 1 : 0;
        $pdo->prepare('UPDATE flow_auto_decision SET human_action=?, human_by=?, agreement=?, human_at=? WHERE id=?')
            ->execute([$human, $actor, $agreement, date('Y-m-d H:i:s'), (int) $row['id']]);

        $tripped = false;
        if ($agreement === 0 && self::nodeEnabled($nodeId)) {
            $cfg = self::config();
            if (self::isCircuitBroken($nodeId, $cfg['break_streak'])) {
                $tripped = self::setNode($nodeId, false, 'system:circuit-break');
            }
        }
        return ['ok' => true, 'agreement' => $agreement, 'ai_action' => $aiAction, 'human_action' => $human,
            'circuit_tripped' => $tripped, 'stats' => self::stats($nodeId)];
    }

    /** 设置节点白名单（仅由已鉴权的配置路由调用） */
    public static function setNode(int $nodeId, bool $enable, string $actor): bool
    {
        self::ensureSchema();
        $cfg = self::config();
        $nodes = $cfg['nodes'];
        if ($enable) {
            if (!in_array($nodeId, $nodes, true)) { $nodes[] = $nodeId; }
        } else {
            $nodes = array_values(array_filter($nodes, fn($v) => $v !== $nodeId));
        }
        Config::set(self::K_NODES, json_encode($nodes), $actor);
        try {
            Database::pdo()->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$actor, $enable ? 'flow_auto_approve_enable' : 'flow_auto_approve_disable', 'flow', 'flow_node', $nodeId,
                    'AI 自动审批节点白名单' . ($enable ? '新增' : '摘除') . ' node=' . $nodeId, date('Y-m-d H:i:s')]);
        } catch (Throwable $e) { /* 审计失败不阻断配置，但上层可查 operation_log */ }
        return self::nodeEnabled($nodeId) === $enable;
    }

    /** 全局总闸（一键回滚：设为 false 后所有节点立即回人工） */
    public static function setGlobal(bool $enable, string $actor): bool
    {
        self::ensureSchema();
        Config::set(self::K_ENABLED, $enable ? 'true' : 'false', $actor);
        try {
            Database::pdo()->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$actor, $enable ? 'flow_auto_approve_on' : 'flow_auto_approve_off', 'flow', 'flow_auto_approve', 0,
                    'AI 自动审批总闸' . ($enable ? '开启' : '关闭（一键回滚）'), date('Y-m-d H:i:s')]);
        } catch (Throwable $e) {}
        return self::config()['enabled'] === $enable;
    }

    /** 全量概览（配置 + 各白名单节点统计），供配置页展示 */
    public static function overview(): array
    {
        self::ensureSchema();
        $cfg = self::config();
        $rows = [];
        foreach ($cfg['nodes'] as $nid) { $rows[] = self::stats($nid); }
        return ['ok' => true, 'config' => $cfg, 'nodes' => $rows,
            'note' => '默认全关；白名单节点仍须通过样本/一致率门槛才会自动通过；red 永不自动放行'];
    }

    /** 台账明细（审计用，限制条数） */
    public static function decisions(int $nodeId = 0, int $limit = 50): array
    {
        self::ensureSchema();
        $limit = max(1, min(200, $limit));
        $where = $nodeId > 0 ? 'WHERE node_id=' . $nodeId : '';
        $rows = Database::pdo()->query("SELECT * FROM flow_auto_decision {$where} ORDER BY id DESC LIMIT {$limit}")->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'rows' => $rows, 'count' => count($rows)];
    }
}
