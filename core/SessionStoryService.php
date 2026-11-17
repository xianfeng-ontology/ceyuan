<?php
/* ═══════════════════════════════════════════════════════════
 * 🧵 SessionStoryService · 事件的叙事层（K1–K4 · PI 评审 A 方案）
 * 2026-10-26 · 基如山位
 * 原则：会话不是聊天，是"同一实体的事件按时间窗聚成的叙事"；
 *       AI 只出三张草稿卡（决策/任务/风险），人确认；回写流程须人触发。
 *       每条 AI 产出必须带 derived_from（来源事件 id）。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class SessionStoryService
{
    /** 原始素材：事件 + 操作 + 判断 */
    public static function parts(string $entity, int $id, int $limit = 200): array
    {
        $pdo = Database::pdo();
        $out = [];
        $st = $pdo->prepare("SELECT id,event_type,created_at,payload,derived_from FROM event_log WHERE entity=? AND entity_id=? ORDER BY created_at ASC LIMIT ?");
        $st->execute([$entity, $id, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['at' => $r['created_at'], 'kind' => 'event', 'id' => (int) $r['id'], 'type' => $r['event_type'], 'summary' => mb_substr((string) $r['payload'], 0, 160)];
        }
        $st = $pdo->prepare("SELECT id,action,detail,user_name,created_at,actor_kind FROM operation_log WHERE entity=? AND entity_id=? ORDER BY created_at ASC LIMIT ?");
        $st->execute([$entity, $id, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['at' => $r['created_at'], 'kind' => 'op', 'id' => (int) $r['id'], 'type' => $r['action'], 'by' => $r['user_name'], 'actor_kind' => $r['actor_kind'] ?? 'human', 'summary' => mb_substr((string) $r['detail'], 0, 160)];
        }
        $st = $pdo->prepare("SELECT id,chosen,rejected_reason,outcome,decided_by,created_at,derived_from FROM decision_trace WHERE subject_type=? AND subject_id=? ORDER BY created_at ASC LIMIT ?");
        $st->execute([$entity, $id, $limit]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['at' => $r['created_at'], 'kind' => 'decision', 'id' => (int) $r['id'], 'type' => 'decision', 'by' => $r['decided_by'],
                'summary' => '选中：' . mb_substr((string) $r['chosen'], 0, 80) . ($r['rejected_reason'] !== '' ? '｜否决：' . mb_substr((string) $r['rejected_reason'], 0, 60) : ''), 'outcome' => $r['outcome']];
        }
        usort($out, fn($a, $b) => strcmp((string) $a['at'], (string) $b['at']));
        return $out;
    }

    /** 按时间窗（默认 30 分钟静默即切会话）聚合 */
    public static function sessions(string $entity, int $id, int $gapMin = 30): array
    {
        $parts = self::parts($entity, $id);
        $sessions = []; $cur = null; $lastTs = null;
        foreach ($parts as $p) {
            $ts = strtotime((string) $p['at']);
            if ($cur === null || ($lastTs !== null && ($ts - $lastTs) > $gapMin * 60)) {
                if ($cur !== null) { $sessions[] = $cur; }
                $cur = ['start' => $p['at'], 'end' => $p['at'], 'items' => []];
            }
            $cur['items'][] = $p;
            $cur['end'] = $p['at'];
            $lastTs = $ts;
        }
        if ($cur !== null) { $sessions[] = $cur; }
        return ['ok' => true, 'entity' => $entity, 'id' => $id, 'gap_min' => $gapMin, 'count' => count($sessions), 'sessions' => $sessions];
    }

    /** 近期事件 id（供 derived_from） */
    public static function recentEventIds(string $entity, int $id, int $limit = 8): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id FROM event_log WHERE entity=? AND entity_id=? ORDER BY id DESC LIMIT ?");
        $st->execute([$entity, $id, $limit]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    }

    /* ── K3 摘要任务 ── */
    public static function enqueue(string $entity, int $id, string $user): array
    {
        $pdo = Database::pdo();
        $pdo->prepare("INSERT INTO session_summary_jobs (entity,entity_id,status,requested_by,created_at) VALUES (?,?, 'pending', ?, ?)")
            ->execute([$entity, $id, $user, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'job_id' => (int) $pdo->lastInsertId(), 'note' => '异步：由 shell/session-summary-worker.php 消费（chat2api 慢 10-60s 可接受）'];
    }

    /** 执行一个任务（CLI 调用；AI 只出三卡草稿） */
    public static function runJob(int $jobId): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM session_summary_jobs WHERE id=?"); $st->execute([$jobId]);
        $job = $st->fetch(PDO::FETCH_ASSOC);
        if (!$job || $job['status'] !== 'pending') { return ['ok' => false, 'error' => '任务不存在或非 pending']; }
        $pdo->prepare("UPDATE session_summary_jobs SET status='running', started_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $jobId]);
        try {
            $parts = self::parts((string) $job['entity'], (int) $job['entity_id']);
            if (!$parts) { throw new RuntimeException('该对象无事件/操作/判断，无法成会话'); }
            $eventIds = self::recentEventIds((string) $job['entity'], (int) $job['entity_id']);
            $lines = [];
            foreach ($parts as $p) { $lines[] = $p['at'] . ' [' . $p['kind'] . '/' . $p['type'] . '] ' . ($p['by'] ?? '') . '：' . $p['summary']; }
            $text = implode("\n", $lines);
            require_once __DIR__ . '/ModelRouter.php';
            $prompt = "你是企业事件整理助手。下面是同一业务对象的事件序列。请只输出 JSON："
                . '{"decision":"一句话：关键决策及依据","task":"一句话：下一步任务（含谁做/何时）","risk":"一句话：最大风险或空字符串"}。'
                . "禁止编造序列中不存在的信息；不确定就写\"证据不足\"。\n\n" . $text;
            $r = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.2, 'max_tokens' => 500]);
            if (!$r) { throw new RuntimeException('LLM 不可达'); }
            $ans = trim((string) ($r['content'] ?? ''));
            $json = null;
            if (preg_match('/\{.*\}/s', $ans, $m)) { $json = json_decode($m[0], true); }
            if (!is_array($json)) { $json = ['decision' => $ans, 'task' => '', 'risk' => '']; }
            $cards = [
                ['decision', '关键决策', (string) ($json['decision'] ?? '')],
                ['task', '下一步任务', (string) ($json['task'] ?? '')],
                ['risk', '风险提示', (string) ($json['risk'] ?? '')],
            ];
            $n = 0;
            $ins = $pdo->prepare("INSERT INTO session_cards (job_id,entity,entity_id,card_type,title,body,derived_from,status,created_at) VALUES (?,?,?,?,?,?,?, 'draft', ?)");
            foreach ($cards as $c) {
                if (trim($c[2]) === '') { continue; }
                $ins->execute([$jobId, $job['entity'], (int) $job['entity_id'], $c[0], $c[1], $c[2], json_encode($eventIds), date('Y-m-d H:i:s')]);
                $n++;
            }
            $pdo->prepare("UPDATE session_summary_jobs SET status='done', finished_at=? WHERE id=?")->execute([date('Y-m-d H:i:s'), $jobId]);
            return ['ok' => true, 'job_id' => $jobId, 'cards' => $n, 'derived_from' => $eventIds, 'model' => $r['model'] ?? ''];
        } catch (Throwable $e) {
            $pdo->prepare("UPDATE session_summary_jobs SET status='failed', error=?, finished_at=? WHERE id=?")->execute([mb_substr($e->getMessage(), 0, 200), date('Y-m-d H:i:s'), $jobId]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function cards(string $entity, int $id): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM session_cards WHERE entity=? AND entity_id=? ORDER BY id DESC LIMIT 30");
        $st->execute([$entity, $id]);
        return ['ok' => true, 'cards' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    public static function confirmCard(int $cardId, string $user, string $action = 'confirm'): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM session_cards WHERE id=?"); $st->execute([$cardId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) { return ['ok' => false, 'error' => '卡片不存在']; }
        if ($c['status'] !== 'draft') { return ['ok' => false, 'error' => '非 draft']; }
        $status = $action === 'reject' ? 'rejected' : 'confirmed';
        $pdo->prepare("UPDATE session_cards SET status=?, confirmed_by=?, confirmed_at=? WHERE id=?")->execute([$status, $user, date('Y-m-d H:i:s'), $cardId]);
        return ['ok' => true, 'status' => $status];
    }

    /** K4：确认后的任务卡回写流程（人触发；不自动审批） */
    public static function writeback(int $cardId, string $user, int $flowId = 787): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM session_cards WHERE id=?"); $st->execute([$cardId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) { return ['ok' => false, 'error' => '卡片不存在']; }
        if ($c['status'] !== 'confirmed') { return ['ok' => false, 'error' => '须先确认']; }
        if (!empty($c['flow_instance_id'])) { return ['ok' => false, 'error' => '已回写 #' . $c['flow_instance_id']]; }
        require_once __DIR__ . '/FlowEngine.php';
        $bizData = ['source' => 'session_card', 'card_id' => $cardId, 'summary' => $c['body'], 'derived_from' => $c['derived_from'], 'object' => $c['entity'] . '#' . $c['entity_id']];
        $r = FlowEngine::start($flowId, 'session-card', $cardId, 'CARD-' . $cardId, $bizData, ['username' => $user, 'name' => $user, 'role' => 'admin'], ['source' => 'ai_draft']);
        if (empty($r['ok']) && empty($r['iid'])) { return ['ok' => false, 'error' => '流程启动失败：' . json_encode($r, JSON_UNESCAPED_UNICODE)]; }
        $iid = (int) ($r['id'] ?? $r['iid'] ?? $r['instance_id'] ?? 0);
        if ($iid <= 0) { return ['ok' => false, 'error' => '流程启动未返回实例号：' . json_encode($r, JSON_UNESCAPED_UNICODE)]; }
        $pdo->prepare("UPDATE session_cards SET flow_instance_id=? WHERE id=?")->execute([$iid, $cardId]);
        return ['ok' => true, 'flow_instance_id' => $iid, 'note' => '已建流程实例（未审批，须人工走流程）'];
    }

    /** K5：证据来源分布（event/op/decision） */
    public static function evidenceStats(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT derived_from FROM session_cards WHERE status='confirmed'")->fetchAll(PDO::FETCH_COLUMN);
        $tot = 0; $with = 0; $ids = [];
        foreach ($rows as $r) { $tot++; $a = json_decode((string) $r, true); if (is_array($a) && $a) { $with++; foreach ($a as $i) $ids[] = (int) $i; } }
        $src = ['event' => 0, 'op' => 0, 'decision' => 0];
        if ($ids) {
            $in = implode(',', array_map('intval', array_unique($ids)));
            $src['event'] = (int) $pdo->query("SELECT COUNT(*) FROM event_log WHERE id IN ($in)")->fetchColumn();
        }
        return ['ok' => true, 'confirmed_cards' => $tot, 'with_derived_from' => $with,
            'derived_rate' => $tot > 0 ? round($with / $tot * 100, 1) : 0.0,
            'source_breakdown' => $src,
            'definition' => '确认卡中 derived_from 非空占比；来源分布=引用事件 id 落在 event_log 的数量'];
    }
}
