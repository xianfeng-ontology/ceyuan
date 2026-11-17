<?php
/* ═══════════════════════════════════════════════════════════
 * 🧭 DecisionTraceService · 决策轨迹（Creative Trajectory 平台化）
 * 2026-10-23 · 基如山位 · 纠偏B（战略复盘二）
 * 为什么：企业壁垒不是模型，是"为什么这么判"的轨迹——备选、否决理由、依据规则、结果反馈。
 * 三个写入点：①AI 建议被采纳/修改/拒绝 ②人工审批意见 ③结果回填
 * 铁律：只追加不修改（轨迹是历史，不是状态）；100% prepared statement。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class DecisionTraceService
{
    /** 记录一条轨迹。$options 可为数组（备选方案）；其余为标量。 */
    public static function record(
        string $subjectType,
        int $subjectId,
        array $options,
        string $chosen,
        string $rejectedReason = '',
        string $rulesApplied = '',
        string $decidedBy = '',
        int $intentId = 0,
        string $outcome = '',
        string $outcomeMetric = ''
    ): array {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $st = $pdo->prepare('INSERT INTO decision_trace (subject_type,subject_id,intent_id,options_json,chosen,rejected_reason,rules_applied,decided_by,outcome,outcome_metric,outcome_at,created_at)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([
            $subjectType, $subjectId, $intentId,
            json_encode($options, JSON_UNESCAPED_UNICODE),
            mb_substr($chosen, 0, 1000),
            mb_substr($rejectedReason, 0, 1000),
            mb_substr($rulesApplied, 0, 1000),
            $decidedBy,
            mb_substr($outcome, 0, 1000),
            mb_substr($outcomeMetric, 0, 200),
            $outcome !== '' ? $now : '',
            $now,
        ]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()];
    }

    /** 结果回填：给某对象最新一条轨迹补 outcome（只补空，不改历史结论） */
    public static function reportOutcome(string $subjectType, int $subjectId, string $outcome, string $metric = ''): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id FROM decision_trace WHERE subject_type=? AND subject_id=? AND outcome="" ORDER BY id DESC LIMIT 1');
        $st->execute([$subjectType, $subjectId]);
        $id = (int) $st->fetchColumn();
        if ($id <= 0) { return ['ok' => false, 'error' => '无待回填轨迹']; }
        $pdo->prepare('UPDATE decision_trace SET outcome=?, outcome_metric=?, outcome_at=? WHERE id=?')
            ->execute([mb_substr($outcome, 0, 1000), mb_substr($metric, 0, 200), date('Y-m-d H:i:s'), $id]);
        return ['ok' => true, 'id' => $id];
    }

    /** 某对象的轨迹时间线（回溯视图数据源） */
    public static function timeline(string $subjectType, int $subjectId): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM decision_trace WHERE subject_type=? AND subject_id=? ORDER BY id ASC');
        $st->execute([$subjectType, $subjectId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['options'] = json_decode((string) $r['options_json'], true) ?: [];
            unset($r['options_json']);
            $out[] = $r;
        }
        return $out;
    }

    /** 最近轨迹（治理仪表/审计抽样用） */
    public static function recent(int $limit = 20, string $subjectType = ''): array
    {
        $pdo = Database::pdo();
        if ($subjectType !== '') {
            $st = $pdo->prepare('SELECT * FROM decision_trace WHERE subject_type=? ORDER BY id DESC LIMIT ?');
            $st->execute([$subjectType, $limit]);
        } else {
            $st = $pdo->prepare('SELECT * FROM decision_trace ORDER BY id DESC LIMIT ?');
            $st->execute([$limit]);
        }
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) { $r['options'] = json_decode((string) $r['options_json'], true) ?: []; unset($r['options_json']); }
        return $rows;
    }

    /** 轨迹覆盖率（治理指标：有轨迹的任务/总任务） */
    public static function coverage(): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status IN ('done','paused')")->fetchColumn();
        $with = (int) $pdo->query("SELECT COUNT(DISTINCT subject_id) FROM decision_trace WHERE subject_type='agent_task'")->fetchColumn();
        return ['total' => $total, 'with_trace' => $with, 'rate' => $total > 0 ? round($with / $total * 100, 1) : 0.0];
    }
}
