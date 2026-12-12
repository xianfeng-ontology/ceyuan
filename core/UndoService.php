<?php
/**
 * UndoService —— 单动作回退（第3件，2026-12-03）
 * ============================================================================
 * 数据来源：`undo_op`（由 **SQLite 触发器**在业务表 UPDATE 时自动快照，业务路由零改动）
 *
 * 回退语义（三条铁律）：
 *   1. **条件回退（CAS）**：只有"当前值仍等于 after_json"才允许回退；
 *      若已被别人再次修改 ⇒ 判 `conflict`，**绝不覆盖**别人的改动。
 *   2. **幂等**：同一条 undo_op 只能回退一次（status: open → undone）。
 *   3. **留痕**：回退本身写 `operation_log`，且**不再产生新的 undo_op**（防无限套娃）。
 */
require_once __DIR__ . '/Database.php';

final class UndoService
{
    /** 允许回退的表（白名单：只做业务数据，不做配置/审计） */
    private const ALLOW = ['generic_records'];

    private static function pdo(): PDO { return Database::pdo(); }

    /** 可回退操作清单 */
    public static function listOpen(int $limit = 20): array
    {
        $limit = max(1, min(100, $limit));
        $sql = 'SELECT id,table_name,pk,op,status,ts,length(COALESCE(before_json,\'\')) blen
                FROM undo_op WHERE status=? ORDER BY id DESC LIMIT ' . $limit;
        $st = self::pdo()->prepare($sql);
        $st->execute(['open']);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 预览：这条回退会把什么改回什么 */
    public static function preview(int $opId): array
    {
        $st = self::pdo()->prepare('SELECT * FROM undo_op WHERE id=?');
        $st->execute([$opId]);
        $op = $st->fetch(PDO::FETCH_ASSOC);
        if (!$op) return ['ok' => false, 'error' => '回退记录不存在'];
        if (!in_array($op['table_name'], self::ALLOW, true)) return ['ok' => false, 'error' => '该表不在回退白名单'];
        $pdo = self::pdo();
        $cur = $pdo->prepare('SELECT * FROM "' . $op['table_name'] . '" WHERE id=?');
        $cur->execute([(int)$op['pk']]);
        $row = $cur->fetch(PDO::FETCH_ASSOC);
        $before = json_decode((string)$op['before_json'], true) ?: [];
        $after  = json_decode((string)$op['after_json'], true) ?: [];
        $current = $row ? (json_decode((string)($row['data_json'] ?? ''), true) ?: []) : null;
        $changedKeys = [];
        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $k) {
            if (($before[$k] ?? null) !== ($after[$k] ?? null)) $changedKeys[] = $k;
        }
        $stale = $current !== null && json_encode($current, JSON_UNESCAPED_UNICODE) !== json_encode($after, JSON_UNESCAPED_UNICODE);
        return ['ok' => true, 'op' => $op, 'exists' => $row !== false, 'changed_keys' => $changedKeys,
                'stale' => $stale, 'status' => $op['status'],
                'note' => $stale ? '当前值已不是当时的"新值" ⇒ 回退会判冲突（不覆盖他人改动）' : '可安全回退'];
    }

    /** 执行回退 */
    public static function apply(int $opId, string $by = ''): array
    {
        $pdo = self::pdo();
        $st = $pdo->prepare('SELECT * FROM undo_op WHERE id=?');
        $st->execute([$opId]);
        $op = $st->fetch(PDO::FETCH_ASSOC);
        if (!$op) return ['ok' => false, 'code' => 'NOT_FOUND', 'error' => '回退记录不存在'];
        if ($op['status'] !== 'open') return ['ok' => false, 'code' => 'ALREADY', 'error' => '该操作已回退过（status=' . $op['status'] . '）'];
        if (!in_array($op['table_name'], self::ALLOW, true)) return ['ok' => false, 'code' => 'TABLE_DENIED', 'error' => '该表不在回退白名单'];

        $table = $op['table_name']; $pk = (int)$op['pk'];
        $cur = $pdo->prepare('SELECT * FROM "' . $table . '" WHERE id=?');
        $cur->execute([$pk]);
        $row = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$row) return ['ok' => false, 'code' => 'GONE', 'error' => '目标记录已不存在'];

        /* CAS：只有当前值仍等于 after 才回退 */
        $curJson = (string)($row['data_json'] ?? '');
        if ($curJson !== (string)$op['after_json']) {
            $pdo->prepare("UPDATE undo_op SET status='conflict' WHERE id=?")->execute([$opId]);
            return ['ok' => false, 'code' => 'CONFLICT',
                'error' => '目标记录已被再次修改，回退会覆盖他人改动 —— 已标记 conflict，请人工核对'];
        }

        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE "' . $table . '" SET data_json=?, updated_at=? WHERE id=?')
            ->execute([(string)$op['before_json'], $now, $pk]);
        $pdo->prepare("UPDATE undo_op SET status='undone', undone_at=?, undone_by=? WHERE id=?")
            ->execute([$now, $by, $opId]);
        try {
            $pdo->prepare('INSERT INTO operation_log (user_name,action,module,entity,entity_id,detail,created_at) VALUES (?,?,?,?,?,?,?)')
                ->execute([$by, 'undo_apply', 'undo', $table, $pk, "回退 undo_op#{$opId}", $now]);
        } catch (Throwable $e) { }
        return ['ok' => true, 'op_id' => $opId, 'table' => $table, 'pk' => $pk, 'restored_at' => $now];
    }
}
