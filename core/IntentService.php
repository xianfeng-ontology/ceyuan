<?php
/* ═══════════════════════════════════════════════════════════
 * 🧭 IntentService · 意图对象（跨天持有意图）
 * 2026-10-23 · 基如山位 · 纠偏A + C（战略复盘二）
 * 为什么：一次任务 ≠ 意图。意图要有目标/约束/成功判据/已试路径/下一步/策略门，
 *         能跨天推进，出界才呼人（AI 用人 v1）。
 * 策略门（checkpoint_policy JSON）：
 *   auto_confirm: true|false   —— 门内自动确认执行（否则呼人确认）
 *   interval_hours: 24         —— 下次推进间隔
 *   amount_max: 0              —— 金额上限（0=不限；预留，业务侧填）
 *   risk_max: medium           —— 允许自动推进的最高风险（low/medium/high）
 *   require_human_on: red      —— 出现该级别必须呼人
 * 铁律：出界必呼人（AutoException）；轨迹必记（DecisionTraceService）。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class IntentService
{
    public static function create(array $d, string $user): array
    {
        $pdo = Database::pdo();
        $title = trim((string) ($d['title'] ?? ''));
        if ($title === '') { return ['ok' => false, 'error' => '意图标题必填']; }
        $now = date('Y-m-d H:i:s');
        $chain = strtoupper(trim((string) ($d['chain'] ?? '')));
        /* 🚦 纠偏I（2026-10-24）：按链默认策略门——低风险自动、高风险呼人（不再"每一步确认"）
           A 审批预审=低风险自动；B 质量异常=红级呼人（人工）；C 跨系统问答=只读自动；D 前台判断=人工 */
        $chainDefaults = [
            'A' => ['auto_confirm' => true, 'risk_max' => 'medium', 'require_human_on' => 'red'],
            'B' => ['auto_confirm' => false, 'risk_max' => 'low', 'require_human_on' => 'red'],
            'C' => ['auto_confirm' => true, 'risk_max' => 'medium', 'require_human_on' => 'red'],
            'D' => ['auto_confirm' => false, 'risk_max' => 'low', 'require_human_on' => 'yellow'],
        ];
        $base = ['auto_confirm' => false, 'interval_hours' => 24, 'amount_max' => 0, 'risk_max' => 'medium', 'require_human_on' => 'red'];
        if (isset($chainDefaults[$chain])) { $base = array_merge($base, $chainDefaults[$chain]); }
        $policy = $d['checkpoint_policy'] ?? [];
        if (is_string($policy)) { $policy = json_decode($policy, true) ?: []; }
        $policy = array_merge($base, $policy);
        $st = $pdo->prepare('INSERT INTO intent (title,goal,constraints,success_criteria,horizon_days,state,tried_paths,next_action,next_run_at,checkpoint_policy,owner,created_by,created_at,updated_at,chain)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $st->execute([
            $title,
            (string) ($d['goal'] ?? ''),
            (string) ($d['constraints'] ?? ''),
            (string) ($d['success_criteria'] ?? ''),
            (int) ($d['horizon_days'] ?? 1),
            (string) ($d['state'] ?? 'active'),
            '[]',
            (string) ($d['next_action'] ?? ''),
            (string) ($d['next_run_at'] ?? $now),
            json_encode($policy, JSON_UNESCAPED_UNICODE),
            (string) ($d['owner'] ?? '待指派'),
            $user, $now, $now, $chain,
        ]);
        $id = (int) $pdo->lastInsertId();
        return ['ok' => true, 'id' => $id, 'intent' => self::get($id)];
    }

    public static function get(int $id): ?array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM intent WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return null; }
        $r['tried_paths'] = json_decode((string) $r['tried_paths'], true) ?: [];
        $r['checkpoint_policy'] = json_decode((string) $r['checkpoint_policy'], true) ?: [];
        return $r;
    }

    public static function list(int $limit = 50): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM intent ORDER BY id DESC LIMIT ?');
        $st->execute([$limit]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $r['tried_paths'] = json_decode((string) $r['tried_paths'], true) ?: [];
            $r['checkpoint_policy'] = json_decode((string) $r['checkpoint_policy'], true) ?: [];
        }
        return $rows;
    }

    /** 推进一次：到点 + 策略门允许 → 规划（web 入队 / CLI 直跑）；出界/失败 → 呼人（waiting_human + AutoException）
     *  $execute=false：只规划入队（web 用，避免 180s 硬超时）；true：CLI 内规划+执行。 */
    public static function advance(int $id, string $user = 'system', bool $execute = true): array
    {
        require_once __DIR__ . '/OrchestrateService.php';
        $pdo = Database::pdo();
        $it = self::get($id);
        if (!$it) { return ['ok' => false, 'error' => '意图不存在']; }
        if ($it['state'] !== 'active') { return ['ok' => false, 'error' => '意图非 active（当前 ' . $it['state'] . '）']; }
        $now = date('Y-m-d H:i:s');
        if (($it['next_run_at'] ?? '') > $now) { return ['ok' => false, 'error' => '未到推进时间（' . $it['next_run_at'] . '）']; }

        $policy = $it['checkpoint_policy'];
        $autoConfirm = !empty($policy['auto_confirm']);

        /* 组执行语句：意图 = 目标 + 约束 + 成功判据 + 下一步 */
        $q = $it['title'];
        if ($it['goal'] !== '') { $q .= '。目标：' . $it['goal']; }
        if ($it['constraints'] !== '') { $q .= '。约束：' . $it['constraints']; }
        if ($it['success_criteria'] !== '') { $q .= '。成功判据：' . $it['success_criteria']; }
        if ($it['next_action'] !== '') { $q .= '。本次下一步：' . $it['next_action']; }

        $p = OrchestrateService::plan($q, $user);
        if (empty($p['ok'])) {
            return self::escalate($id, '规划失败：' . ($p['error'] ?? '未知'), $user);
        }
        $cards = $p['cards'];
        $st = $pdo->prepare('INSERT INTO agent_tasks (summary,query_text,cards_json,status,created_by,created_at,intent_id) VALUES (?,?,?,?,?,?,?)');
        $st->execute([mb_substr($it['title'], 0, 120), $q, json_encode($cards, JSON_UNESCAPED_UNICODE), 'draft', $user, $now, $id]);
        $tid = (int) $pdo->lastInsertId();
        $pdo->prepare('UPDATE intent SET last_task_id=?, updated_at=? WHERE id=?')->execute([$tid, $now, $id]);
        if (!$autoConfirm) {
            /* 策略门关：呼人确认（AI 只准备草案） */
            $res = self::escalate($id, '意图已拆解为任务 #' . $tid . '，等待人工确认后执行', $user, $tid);
            $res['task_id'] = $tid;
            return $res;
        }
        /* 策略门开：自动确认执行
           ⚠️ 架构纪律（2026-10-23 实测）：php-cgi web 进程有 180s 硬超时（ini_set 抬不动），
              而一条链可能 >180s（LLM 慢/多卡）⇒ web 只【入队】，由 CLI 调度器（intent-tick，无超时）执行。
           $execute=false：入队返回；true：CLI 内直接跑。 */
        if (!$execute) {
            $pdo->prepare('UPDATE intent SET state=?, updated_at=? WHERE id=?')->execute(['queued', $now, $id]);
            return ['ok' => true, 'intent_id' => $id, 'task_id' => $tid, 'state' => 'queued', 'queued' => true,
                'tip' => '已入队：由调度器（intent-tick）后台执行，完成后回写轨迹'];
        }
        return self::executeTask($id, $tid, $user);
    }

    /** 执行已入队的意图任务（CLI 调用）：confirmAndRun → 轨迹 → tried_paths → 排下一轮/呼人 */
    public static function executeTask(int $id, int $taskId, string $user = 'scheduler'): array
    {
        require_once __DIR__ . '/OrchestrateService.php';
        $pdo = Database::pdo();
        $it = self::get($id);
        if (!$it) { return ['ok' => false, 'error' => '意图不存在']; }
        if ($taskId <= 0) { $taskId = (int) $it['last_task_id']; }
        if ($taskId <= 0) { return self::escalate($id, '无待执行任务', $user); }
        $now = date('Y-m-d H:i:s');
        $policy = $it['checkpoint_policy'];
        $stT = $pdo->prepare('SELECT cards_json FROM agent_tasks WHERE id=?'); $stT->execute([$taskId]);
        $cards = json_decode((string) $stT->fetchColumn(), true) ?: [];
        $stT->closeCursor();
        /* 🔒 SQLite 锁纪律（P0-2 家族）：执行期不得持有本进程写连接——旧 $pdo/未关语句会与新连接互锁 */
        $pdo = null;
        Database::closeForOrchestrate();
        $r = OrchestrateService::confirmAndRun($taskId, $user);
        $pdo = Database::pdo();   /* 执行后重取（旧句柄已释放） */
        $final = (string) ($r['status'] ?? '');
        $digest = (string) ($r['answer_digest'] ?? '');
        require_once __DIR__ . '/DecisionTraceService.php';
        /* outcome 永不空：成功写摘要；失败写原因（轨迹可读性，纠偏B 判据） */
        $outcomeTxt = $digest !== '' ? $digest : ($final === 'done' ? '（完成，无摘要）' : '执行未完成（' . $final . '）');
        DecisionTraceService::record('intent', $id, array_map(fn($c) => (string) ($c['agent_code'] ?? '') . ':' . mb_substr((string) ($c['task'] ?? ''), 0, 60), $cards),
            'task#' . $taskId . ' ' . $final, $final === 'done' ? '' : '执行未完成（' . $final . '）',
            '意图策略门 auto_confirm', $user, $id, mb_substr($outcomeTxt, 0, 300), 'chain_ms=' . (int) ($r['chain_ms'] ?? 0));
        $tried = $it['tried_paths'];
        $tried[] = ['at' => $now, 'task_id' => $taskId, 'final' => $final, 'digest' => mb_substr($digest, 0, 120)];
        $pdo->prepare('UPDATE intent SET tried_paths=?, updated_at=? WHERE id=?')->execute([json_encode($tried, JSON_UNESCAPED_UNICODE), $now, $id]);
        if ($final === 'done') {
            $interval = max(1, (int) ($policy['interval_hours'] ?? 24));
            $next = date('Y-m-d H:i:s', time() + $interval * 3600);
            $pdo->prepare('UPDATE intent SET next_run_at=?, state=? WHERE id=?')->execute([$next, 'active', $id]);
            return ['ok' => true, 'intent_id' => $id, 'task_id' => $taskId, 'final' => $final, 'next_run_at' => $next];
        }
        return self::escalate($id, '执行暂停（' . $final . '）：' . mb_substr((string) ($r['fail_class'] ?? ''), 0, 40), $user, $taskId);
    }

    /** 呼人：状态置 waiting_human + 统一异常推送（AutoException 复用） */
    private static function escalate(int $id, string $reason, string $user, int $taskId = 0): array
    {
        $pdo = Database::pdo();
        $pdo->prepare('UPDATE intent SET state=?, updated_at=? WHERE id=?')->execute(['waiting_human', date('Y-m-d H:i:s'), $id]);
        try {
            require_once __DIR__ . '/AutoException.php';
            AutoException::raise('intent', 'intent', $id, 'yellow', '意图需人工介入', $reason, $user);
        } catch (Throwable $e) {}
        try {
            require_once __DIR__ . '/DecisionTraceService.php';
            DecisionTraceService::record('intent', $id, [], 'waiting_human', $reason, 'intent escalate', $user, $id);
        } catch (Throwable $e) {}
        return ['ok' => true, 'intent_id' => $id, 'state' => 'waiting_human', 'reason' => $reason, 'task_id' => $taskId];
    }

    /** 人工放行：waiting_human → active（下一轮再推进） */
    public static function resume(int $id, string $user, string $note = ''): array
    {
        $pdo = Database::pdo();
        $it = self::get($id);
        if (!$it) { return ['ok' => false, 'error' => '意图不存在']; }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('UPDATE intent SET state=?, next_run_at=?, updated_at=? WHERE id=?')->execute(['active', $now, $now, $id]);
        try {
            require_once __DIR__ . '/DecisionTraceService.php';
            DecisionTraceService::record('intent', $id, [], 'resumed', $note, '人工放行', $user, $id);
        } catch (Throwable $e) {}
        return ['ok' => true, 'intent_id' => $id, 'state' => 'active'];
    }

    /** 调度入口（CLI·无超时）：①先执行已入队意图 ②再推进到点 active 意图 */
    public static function tick(string $user = 'scheduler'): array
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $out = [];
        /* ① 已入队：执行 */
        $q = $pdo->prepare("SELECT id, last_task_id FROM intent WHERE state='queued' ORDER BY id ASC LIMIT 20");
        $q->execute();
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = ['intent_id' => (int) $row['id'], 'phase' => 'queued']
                + self::executeTask((int) $row['id'], (int) $row['last_task_id'], $user);
        }
        /* ② 到点 active：规划（CLI 内可直接执行） */
        $st = $pdo->prepare("SELECT id FROM intent WHERE state='active' AND (next_run_at='' OR next_run_at<=?) ORDER BY id ASC LIMIT 20");
        $st->execute([$now]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $iid) {
            $out[] = ['intent_id' => (int) $iid, 'phase' => 'due']
                + self::advance((int) $iid, $user, true);
        }
        return ['ok' => true, 'ran' => count($out), 'results' => $out];
    }
}
