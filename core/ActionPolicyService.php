<?php
/**
 * ActionPolicyService —— 第2件：动作二维四象限（2026-12-03）
 * ============================================================================
 * 为什么需要：现有护栏只看「问题数」（green/yellow/red）与「统计一致率」
 *   ⇒ **从不问"这次失败能不能恢复"**。同一句"自动通过"，在只读核验与推进业务之间
 *     代价差着数量级。
 *
 * 两个轴（必须在库里写清依据，不许拍脑袋）：
 *   V = auto_verifiable  结果能否自动验证（有确定性校验器 / 产物可机检）
 *   R = recoverable      失败影响能否恢复（有回滚手段 / 影响可撤销）
 *
 * 映射（唯一权威）：X=能否自动验证（左可/右不可）；Y=能否恢复（上可/下不可）
 *   左上 V=1 R=1  无人值守        allow_auto=1  need_confirm=0
 *   右上 V=0 R=1  抽检            allow_auto=1  sample_rate>0
 *   左下 V=1 R=0  自动准备+授权    allow_auto=0  need_confirm=1
 *   右下 V=0 R=0  人主导          allow_auto=0  need_confirm=1
 *
 * **保守默认：未评估 ⇒ 按右下处理（allow_auto=0）** —— 不允许"没评过就自动"。
 */
require_once __DIR__ . '/Database.php';

final class ActionPolicyService
{
    public const Q_TOPLEFT  = '左上·无人值守';
    public const Q_TOPRIGHT = '右上·抽检';
    public const Q_BOTLEFT  = '左下·自动准备+授权';
    public const Q_BOTRIGHT = '右下·人主导';

    private static function pdo(): PDO { return Database::pdo(); }

    public static function quadrant(?int $v, ?int $r): string
    {
        $v = (int) $v; $r = (int) $r;
        if ($v && $r)  return self::Q_TOPLEFT;
        if (!$v && $r) return self::Q_TOPRIGHT;
        if ($v && !$r) return self::Q_BOTLEFT;
        return self::Q_BOTRIGHT;
    }

    /** 评估一个动作：未登记 / 未评（NULL）⇒ 右下（保守） */
    public static function assess(string $scope, string $ref): array
    {
        $st = self::pdo()->prepare('SELECT * FROM agent_action_policy WHERE scope=? AND ref=?');
        $st->execute([$scope, $ref]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $assessed = $row && $row['auto_verifiable'] !== null && $row['recoverable'] !== null;
        $v = $assessed ? (int) $row['auto_verifiable'] : 0;
        $r = $assessed ? (int) $row['recoverable'] : 0;
        $q = self::quadrant($v, $r);
        $allowAuto = $assessed && ($q === self::Q_TOPLEFT || $q === self::Q_TOPRIGHT);
        return [
            'assessed'   => (bool) $assessed,
            'scope'      => $scope,
            'ref'        => $ref,
            'title'      => (string) ($row['title'] ?? ''),
            'V'          => $v,
            'R'          => $r,
            'quadrant'   => $q,
            'allow_auto' => $allowAuto,
            'need_confirm' => !$allowAuto,
            'sample_rate'  => $assessed && $q === self::Q_TOPRIGHT ? (float) ($row['sample_rate'] ?: 0.1) : 0.0,
            'verify_method'   => (string) ($row['verify_method'] ?? ''),
            'rollback_method' => (string) ($row['rollback_method'] ?? ''),
            'note'       => (string) ($row['note'] ?? ''),
            'reason'     => $assessed ? 'assessed' : 'not_assessed_default_bottom_right',
        ];
    }

    /** 一句话判据：这个动作允不允许无人值守 */
    public static function allowAuto(string $scope, string $ref): bool
    {
        return (bool) self::assess($scope, $ref)['allow_auto'];
    }

    /** 登记/更新（校验：V=1 必须写验证方式；R=1 必须写回滚方式） */
    public static function set(string $scope, string $ref, ?int $v, ?int $r, array $opt = []): array
    {
        $scope = trim($scope); $ref = trim($ref);
        if ($scope === '' || $ref === '') return ['ok' => false, 'error' => 'scope 与 ref 必填'];
        if ($v === 1 && trim((string) ($opt['verify_method'] ?? '')) === '') {
            return ['ok' => false, 'code' => 'NEED_VERIFY_METHOD', 'error' => 'V=1（结果可自动验证）必须填写 verify_method：用什么机检'];
        }
        if ($r === 1 && trim((string) ($opt['rollback_method'] ?? '')) === '') {
            return ['ok' => false, 'code' => 'NEED_ROLLBACK_METHOD', 'error' => 'R=1（失败可恢复）必须填写 rollback_method：怎么回滚'];
        }
        $pdo = self::pdo();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO agent_action_policy
            (scope,ref,title,auto_verifiable,recoverable,verify_method,rollback_method,sample_rate,note,updated_by,updated_at,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)
            ON CONFLICT(scope,ref) DO UPDATE SET title=excluded.title, auto_verifiable=excluded.auto_verifiable,
              recoverable=excluded.recoverable, verify_method=excluded.verify_method, rollback_method=excluded.rollback_method,
              sample_rate=excluded.sample_rate, note=excluded.note, updated_by=excluded.updated_by, updated_at=excluded.updated_at')
            ->execute([$scope, $ref, (string) ($opt['title'] ?? ''), $v, $r,
                (string) ($opt['verify_method'] ?? ''), (string) ($opt['rollback_method'] ?? ''),
                (float) ($opt['sample_rate'] ?? 0), (string) ($opt['note'] ?? ''),
                (string) ($opt['by'] ?? 'system'), $now, $now]);
        return ['ok' => true] + self::assess($scope, $ref);
    }

    /** 全量清单（含未评估动作；用于管理页） */
    public static function all(): array
    {
        $rows = self::pdo()->query('SELECT * FROM agent_action_policy ORDER BY scope, ref')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $q = self::quadrant($r['auto_verifiable'], $r['recoverable']);
            $r['quadrant'] = $q;
            $r['allow_auto'] = in_array($q, [self::Q_TOPLEFT, self::Q_TOPRIGHT], true)
                && $r['auto_verifiable'] !== null && $r['recoverable'] !== null;
        }
        return $rows;
    }
}
