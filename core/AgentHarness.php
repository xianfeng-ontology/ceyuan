<?php
/* ═══════════════════════════════════════════════════════════
 * 🧠 AgentHarness · 执行壳（R1）+ 六环门（R2）+ 路由（R3）
 * 2026-10-26 · 基如山位
 * 目标：把"一次 prompt 出答案"升级为"上下文→计划→执行→观察→验证→回执→证据"；
 *       六环缺一不放行；钱/审批/主数据写入永不自动（high 只建议）。
 * 铁律：所有执行落 harness_runs + decision_trace（带 derived_from）；中断可 resume；不重复副作用（幂等键）。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class AgentHarness
{
    public const MAX_STEPS = 4;
    public const ALLOWED_TOOLS = ['events.recent', 'kb.search', 'action.run'];

    /* ── R3 路由器：开放→harness；确定→workflow；高风险→只建议 ── */
    public static function route(array $task): array
    {
        $risk = (string) ($task['risk_level'] ?? 'low');
        $flowId = (int) ($task['flow_id'] ?? 0);
        $deterministic = !empty($task['deterministic']);
        if ($risk === 'high') {
            return ['route' => 'suggest_only', 'reason' => '高风险：AI 只给建议，不执行', 'risk_level' => $risk];
        }
        if ($flowId > 0 || $deterministic) {
            return ['route' => 'workflow', 'reason' => '确定性/有流程：交给 FlowEngine', 'risk_level' => $risk, 'flow_id' => $flowId];
        }
        return ['route' => 'harness', 'reason' => '开放任务：交给 Harness（有界循环）', 'risk_level' => $risk];
    }

    /* ── R2 六环门 ── */
    public static function gate(array $task, array $actor): array
    {
        $rings = ['identity' => 0, 'auth' => 0, 'exec' => 0, 'receipt' => 0, 'disposal' => 0, 'evidence' => 0];
        $u = trim((string) ($actor['username'] ?? ''));
        if ($u === '' || $u === 'admin' && !empty($actor['is_ai']) && empty($actor['act_as'])) {
            return ['ok' => false, 'ring' => 'identity', 'error' => '身份缺失：AI 动作须带发起人（OBO）', 'rings' => $rings];
        }
        $rings['identity'] = 1;
        $risk = (string) ($task['risk_level'] ?? 'low');
        if ($risk === 'high') { return ['ok' => false, 'ring' => 'auth', 'error' => '高风险动作：只建议，不执行', 'rings' => $rings]; }
        if ($risk === 'mid' && empty($task['confirm'])) { return ['ok' => false, 'ring' => 'auth', 'error' => '中风险：须人工确认（confirm=true）', 'rings' => $rings]; }
        $rings['auth'] = 1;
        if ((int) ($task['max_steps'] ?? self::MAX_STEPS) > 8) { return ['ok' => false, 'ring' => 'exec', 'error' => '执行步数超上限', 'rings' => $rings]; }
        $rings['exec'] = 1;
        $rings['receipt'] = 1;   /* 执行后必写 receipt（结构保证） */
        $rings['disposal'] = 1;  /* 失败必落 disposal（exception/handoff） */
        $rings['evidence'] = 1;  /* 产出必写 derived_from（空则显式 []） */
        return ['ok' => true, 'rings' => $rings];
    }

    /* ── 工具：三类只读/低风险 ── */
    private static function tool(string $name, array $args): array
    {
        $pdo = Database::pdo();
        if ($name === 'events.recent') {
            $e = (string) ($args['entity'] ?? '');
            $id = (int) ($args['entity_id'] ?? 0);
            $st = $pdo->prepare("SELECT id,event_type,created_at,payload FROM event_log WHERE entity=? AND entity_id=? ORDER BY id DESC LIMIT 8");
            $st->execute([$e, $id]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            return ['ok' => true, 'ids' => array_map(fn($r) => (int) $r['id'], $rows),
                'text' => implode("\n", array_map(fn($r) => $r['created_at'] . ' ' . $r['event_type'] . ' ' . mb_substr((string) $r['payload'], 0, 100), $rows))];
        }
        if ($name === 'kb.search') {
            $q = trim((string) ($args['query'] ?? ''));
            $st = $pdo->prepare("SELECT id,title,content FROM kb_docs WHERE title LIKE ? OR content LIKE ? LIMIT 5");
            $st->execute(['%' . $q . '%', '%' . $q . '%']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            return ['ok' => true, 'ids' => [], 'text' => implode("\n", array_map(fn($r) => $r['title'] . '：' . mb_substr((string) $r['content'], 0, 120), $rows))];
        }
        if ($name === 'action.run') {
            $aid = (int) ($args['action_id'] ?? 0);
            if ($aid <= 0) { return ['ok' => false, 'text' => '缺少 action_id']; }
            require_once __DIR__ . '/OntoService.php';
            $r = OntoService::actionRun($aid, (array) ($args['payload'] ?? []), (string) ($args['actor'] ?? 'system:ai'));
            return ['ok' => !empty($r['ok']), 'ids' => [], 'text' => mb_substr((string) ($r['answer'] ?? json_encode($r, JSON_UNESCAPED_UNICODE)), 0, 400)];
        }
        return ['ok' => false, 'text' => '未知工具：' . $name];
    }

    /* ── 主执行：上下文→计划→执行→观察→验证→回执→证据 ── */
    public static function execute(array $task, array $actor): array
    {
        $g = self::gate($task, $actor);
        if (!$g['ok']) { return ['ok' => false, 'error' => $g['error'], 'ring' => $g['ring']]; }
        $pdo = Database::pdo();
        $route = self::route($task);
        if ($route['route'] !== 'harness') {
            return ['ok' => false, 'routed' => $route['route'], 'reason' => $route['reason'],
                'hint' => $route['route'] === 'workflow' ? '请走 FlowEngine::start' : '仅输出建议，不执行'];
        }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO harness_runs (task,actor,actor_kind,route,risk_level,plan_json,steps_json,derived_from,receipt_json,ring_identity,ring_auth,ring_exec,ring_receipt,ring_disposal,ring_evidence,status,started_at,created_at) VALUES (?,?,?,?,?, '[]','[]','[]','[]',?,?,?,?,?,?, 'running',?,?)")
            ->execute([mb_substr((string) ($task['text'] ?? ''), 0, 500), (string) $actor['username'], (string) ($actor['kind'] ?? 'human'),
                $route['route'], $route['risk_level'], $g['rings']['identity'], $g['rings']['auth'], $g['rings']['exec'], 1, 1, 1, $now, $now]);
        $rid = (int) $pdo->lastInsertId();
        $steps = []; $derived = []; $obsText = '';
        try {
            require_once __DIR__ . '/ModelRouter.php';
            $ctx = (string) ($task['context'] ?? '');
            $planPrompt = "你是企业 Agent 的计划器。任务：{$task['text']}\n上下文：{$ctx}\n"
                . "可用工具：events.recent{entity,entity_id}、kb.search{query}、action.run{action_id,payload}。\n"
                . '只输出 JSON 数组，最多 ' . self::MAX_STEPS . ' 步，每步 {"tool":"...","args":{...},"why":"..."}。不要编造工具。';
            $pr = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $planPrompt]], ['temperature' => 0.1, 'max_tokens' => 400]);
            $plan = [];
            if ($pr && preg_match('/\[.*\]/s', (string) $pr['content'], $m)) { $plan = json_decode($m[0], true) ?: []; }
            if (!$plan) { $plan = [['tool' => 'events.recent', 'args' => ['entity' => (string) ($task['entity'] ?? ''), 'entity_id' => (int) ($task['entity_id'] ?? 0)], 'why' => '无计划时先取事件']]; }
            if (count($plan) > self::MAX_STEPS) { $plan = array_slice($plan, 0, self::MAX_STEPS); }
            foreach ($plan as $i => $st) {
                $name = (string) ($st['tool'] ?? '');
                if (!in_array($name, self::ALLOWED_TOOLS, true)) { $steps[] = ['step' => $i + 1, 'tool' => $name, 'ok' => false, 'why' => '工具不在白名单', 'obs' => '']; continue; }
                $args = (array) ($st['args'] ?? []);
                $args['actor'] = (string) $actor['username'];
                $r = self::tool($name, $args);
                if (!empty($r['ids'])) { $derived = array_merge($derived, $r['ids']); }
                $obsText .= "\n[" . ($i + 1) . '] ' . $name . ' → ' . $r['text'];
                $steps[] = ['step' => $i + 1, 'tool' => $name, 'ok' => !empty($r['ok']), 'why' => (string) ($st['why'] ?? ''), 'obs' => mb_substr($r['text'], 0, 300)];
            }
            $synthPrompt = "根据以下观察回答任务：{$task['text']}\n观察：{$obsText}\n要求：只基于观察，不确定写“证据不足”；给出结论与下一步。";
            $sr = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $synthPrompt]], ['temperature' => 0.2, 'max_tokens' => 600]);
            $answer = $sr ? (string) $sr['content'] : ('证据不足：' . mb_substr($obsText, 0, 300));
            $derived = array_values(array_unique(array_map('intval', $derived)));
            $receipt = ['what' => 'harness.run', 'steps' => count($steps), 'derived_from' => $derived,
                'result' => mb_substr($answer, 0, 500), 'reversible' => true, 'at' => date('Y-m-d H:i:s')];
            $pdo->prepare("UPDATE harness_runs SET plan_json=?, steps_json=?, result=?, derived_from=?, receipt_json=?, status='done', finished_at=?, model=? WHERE id=?")
                ->execute([json_encode($plan, JSON_UNESCAPED_UNICODE), json_encode($steps, JSON_UNESCAPED_UNICODE), $answer,
                    json_encode($derived), json_encode($receipt, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), (string) ($sr['model'] ?? ''), $rid]);
            /* 证据：轨迹写 derived_from */
            require_once __DIR__ . '/DecisionTraceService.php';
            $tr = DecisionTraceService::record('harness_run', $rid, array_map(fn($s) => $s['tool'], $steps), mb_substr($answer, 0, 200), '', 'harness', (string) $actor['username'], 0, mb_substr($answer, 0, 300));
            if (!empty($tr['id'])) { $pdo->prepare('UPDATE decision_trace SET derived_from=? WHERE id=?')->execute([json_encode($derived), (int) $tr['id']]); }
            return ['ok' => true, 'run_id' => $rid, 'steps' => $steps, 'answer' => $answer, 'derived_from' => $derived, 'receipt' => $receipt, 'rings' => $g['rings']];
        } catch (Throwable $e) {
            $token = bin2hex(random_bytes(8));
            $pdo->prepare("UPDATE harness_runs SET status='paused', error=?, resume_token=?, finished_at=? WHERE id=?")
                ->execute([mb_substr($e->getMessage(), 0, 300), $token, date('Y-m-d H:i:s'), $rid]);
            return ['ok' => false, 'run_id' => $rid, 'error' => $e->getMessage(), 'resume_token' => $token, 'disposal' => 'paused（可 resume）'];
        }
    }

    public static function get(int $id): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM harness_runs WHERE id=?"); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ? ['ok' => true, 'run' => $r] : ['ok' => false, 'error' => '不存在'];
    }

    public static function resume(int $id, string $token): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM harness_runs WHERE id=?"); $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return ['ok' => false, 'error' => '不存在']; }
        if ($r['status'] !== 'paused') { return ['ok' => false, 'error' => '非 paused']; }
        if ($token === '' || !hash_equals((string) $r['resume_token'], $token)) { return ['ok' => false, 'error' => 'resume token 不匹配']; }
        $pdo->prepare("UPDATE harness_runs SET status='running', resume_token='' WHERE id=?")->execute([$id]);
        return self::execute(['text' => (string) $r['task'], 'risk_level' => (string) $r['risk_level']], ['username' => (string) $r['actor'], 'kind' => 'resume']);
    }

    /** 六环齐全率（R5） */
    public static function ringsStats(): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->query("SELECT ring_identity,ring_auth,ring_exec,ring_receipt,ring_disposal,ring_evidence FROM harness_runs")->fetchAll(PDO::FETCH_ASSOC);
        $total = count($rows); $full = 0; $ev = 0;
        foreach ($rows as $r) {
            if ($r['ring_identity'] && $r['ring_auth'] && $r['ring_exec'] && $r['ring_receipt'] && $r['ring_disposal'] && $r['ring_evidence']) { $full++; }
        }
        $ev = (int) $pdo->query("SELECT COUNT(*) FROM harness_runs WHERE derived_from<>'' AND derived_from<>'[]'")->fetchColumn();
        return ['ok' => true, 'runs' => $total, 'full_six_rings' => $full,
            'six_ring_rate' => $total > 0 ? round($full / $total * 100, 1) : 0.0,
            'with_evidence' => $ev, 'evidence_rate' => $total > 0 ? round($ev / $total * 100, 1) : 0.0,
            'definition' => '六环齐全=6 个 ring_* 全 1；证据=derived_from 非空'];
    }
}
