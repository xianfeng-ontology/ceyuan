<?php
/**
 * KillSwitchService —— 立即停止（第3件，2026-12-03）
 * ============================================================================
 * 为什么需要：五件套里"停止"一直缺。没有它，Agent 跑飞只能等超时或整库恢复。
 *
 * 三级开关（从宽到窄，任一命中即停）：
 *   global          全平台停（出事时的总闸）
 *   agent:<code>    某个员工停（该员工所有调用）
 *   node:<id>       某个流程节点停（只停这一处）
 *
 * 停止后的行为（fail-safe）：**不调用 LLM、不出草案、直接转人工**，并在 comment 里写明原因。
 */
require_once __DIR__ . '/Database.php';

final class KillSwitchService
{
    private static function pdo(): PDO { return Database::pdo(); }

    /** 是否被停：返回命中的开关（未命中返回 null） */
    public static function hit(?string $agentCode = null, ?int $nodeId = null): ?array
    {
        $pdo = self::pdo();
        $st = $pdo->prepare("SELECT scope,ref,reason,set_by,set_at FROM agent_kill_switch WHERE active=1
                             AND ((scope='global') OR (scope='agent' AND ref=?) OR (scope='node' AND ref=?))");
        $st->execute([(string)($agentCode ?? ''), (string)($nodeId ?? 0)]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public static function isStopped(?string $agentCode = null, ?int $nodeId = null): bool
    {
        return self::hit($agentCode, $nodeId) !== null;
    }

    /** 设置/取消开关（幂等 upsert） */
    public static function set(string $scope, string $ref, bool $active, string $reason = '', string $by = ''): array
    {
        $scope = trim($scope);
        if (!in_array($scope, ['global', 'agent', 'node'], true)) return ['ok' => false, 'error' => 'scope ∈ global|agent|node'];
        $ref = $scope === 'global' ? '' : trim($ref);
        if ($scope !== 'global' && $ref === '') return ['ok' => false, 'error' => 'agent/node 作用域必须给 ref'];
        $pdo = self::pdo();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO agent_kill_switch (scope,ref,active,reason,set_by,set_at,created_at)
                       VALUES (?,?,?,?,?,?,?)
                       ON CONFLICT(scope,ref) DO UPDATE SET active=excluded.active, reason=excluded.reason,
                         set_by=excluded.set_by, set_at=excluded.set_at')
            ->execute([$scope, $ref, $active ? 1 : 0, $reason, $by, $now, $now]);
        try {
            $pdo->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$by, $active ? 'kill_switch_on' : 'kill_switch_off', 'kill', 'agent_kill_switch', 0,
                    "{$scope}:{$ref} " . mb_substr($reason, 0, 120), $now]);
        } catch (Throwable $e) { }
        return ['ok' => true, 'scope' => $scope, 'ref' => $ref, 'active' => $active ? 1 : 0];
    }

    public static function all(): array
    {
        return self::pdo()->query("SELECT scope,ref,active,reason,set_by,set_at FROM agent_kill_switch ORDER BY active DESC, scope, ref")
            ->fetchAll(PDO::FETCH_ASSOC);
    }
}
