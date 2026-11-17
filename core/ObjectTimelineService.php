<?php
/* ═══════════════════════════════════════════════════════════
 * 🕒 ObjectTimelineService · 对象时间线 + 发现时延（纠偏M2 · 战略复盘六）
 * 2026-10-24 · 基如山位
 * 目的：把"单据/日志"变成"对象的一条连续时间线"，并量化"CEO 最晚知道"（发现时延）。
 * 数据源：event_log（业务事件）+ operation_log（操作留痕）+ decision_trace（判断）+ generic_records（对象本体）
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class ObjectTimelineService
{
    /** 对象时间线：entity + id（generic_records.id 或业务主键） */
    public static function timeline(string $entity, int $id, int $limit = 100): array
    {
        $pdo = Database::pdo();
        $events = [];
        $st = $pdo->prepare("SELECT event_type, event_sub, created_at, payload, status FROM event_log WHERE entity=? AND entity_id=? ORDER BY created_at ASC LIMIT ?");
        $st->execute([$entity, $id, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $events[] = ['at' => $r['created_at'], 'kind' => 'event', 'type' => $r['event_type'], 'detail' => mb_substr((string) $r['payload'], 0, 120), 'status' => $r['status']];
        }
        $st = $pdo->prepare("SELECT action, detail, user_name, created_at FROM operation_log WHERE entity=? AND entity_id=? ORDER BY created_at ASC LIMIT ?");
        $st->execute([$entity, $id, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $events[] = ['at' => $r['created_at'], 'kind' => 'op', 'type' => $r['action'], 'detail' => mb_substr((string) $r['detail'], 0, 120), 'by' => $r['user_name']];
        }
        $st = $pdo->prepare("SELECT subject_type, chosen, rejected_reason, outcome, decided_by, created_at FROM decision_trace WHERE subject_type=? AND subject_id=? ORDER BY created_at ASC LIMIT ?");
        $st->execute([$entity, $id, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $events[] = ['at' => $r['created_at'], 'kind' => 'decision', 'type' => $r['subject_type'], 'detail' => '选中：' . mb_substr((string) $r['chosen'], 0, 60) . ($r['rejected_reason'] !== '' ? '｜否决：' . mb_substr((string) $r['rejected_reason'], 0, 60) : ''), 'outcome' => $r['outcome'], 'by' => $r['decided_by']];
        }
        /* 对象本体创建/更新（generic_records 主键 = id） */
        $st = $pdo->prepare("SELECT created_at, updated_at, created_by FROM generic_records WHERE id=? AND entity=?");
        $st->execute([$id, $entity]);
        if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $events[] = ['at' => $r['created_at'], 'kind' => 'record', 'type' => 'created', 'detail' => '对象创建', 'by' => $r['created_by']];
            if ($r['updated_at'] !== '' && $r['updated_at'] !== $r['created_at']) {
                $events[] = ['at' => $r['updated_at'], 'kind' => 'record', 'type' => 'updated', 'detail' => '对象更新'];
            }
        }
        usort($events, fn($a, $b) => strcmp((string) $a['at'], (string) $b['at']));
        return ['ok' => true, 'entity' => $entity, 'id' => $id, 'count' => count($events), 'timeline' => $events];
    }

    /** 发现时延：异常/预警事件 产生 → 被消费（consumed_at）或首次人工处置；P50/P90（分钟） */
    public static function discoveryLatency(int $days = 30): array
    {
        $pdo = Database::pdo();
        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        $st = $pdo->prepare("SELECT id, event_type, created_at, consumed_at FROM event_log WHERE created_at>=? AND consumed_at<>'' ORDER BY id DESC LIMIT 2000");
        $st->execute([$since]);
        $vals = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $a = strtotime((string) $r['created_at']); $b = strtotime((string) $r['consumed_at']);
            if ($a && $b && $b >= $a) { $vals[] = ($b - $a) / 60.0; }
        }
        sort($vals);
        $p = function (array $v, float $q) { if (!$v) return null; $i = (int) floor((count($v) - 1) * $q); return round($v[$i], 1); };
        $bizTotal = (int) $pdo->query("SELECT COUNT(*) FROM event_log WHERE event_type NOT IN ('app.access','verify.flow','intent.parsed','security.critical_op')")->fetchColumn();
        return ['ok' => true, 'window_days' => $days, 'samples' => count($vals),
            'p50_min' => $p($vals, 0.5), 'p90_min' => $p($vals, 0.9),
            'business_events_total' => $bizTotal,
            'definition' => '事件创建→被消费(consumed_at)的分钟数；样本=窗口内有消费时间的事件',
            'note' => 'consumed_at 仅在链路消费时写；人工处置未回填时样本偏少（诚实口径）'];
    }

    /** 业务事件统计（M5 入仪表） */
    public static function businessEvents(int $days = 30): array
    {
        $pdo = Database::pdo();
        $since = date('Y-m-d H:i:s', time() - $days * 86400);
        $rows = [];
        foreach ($pdo->query("SELECT event_type, COUNT(*) n FROM event_log WHERE created_at>='$since' GROUP BY event_type ORDER BY n DESC") as $r) { $rows[$r['event_type']] = (int) $r['n']; }
        $biz = 0; foreach ($rows as $k => $n) { if (!in_array($k, ['app.access', 'verify.flow', 'intent.parsed', 'security.critical_op'], true)) { $biz += $n; } }
        return ['ok' => true, 'window_days' => $days, 'by_type' => $rows, 'business_events' => $biz, 'total' => array_sum($rows)];
    }
}
