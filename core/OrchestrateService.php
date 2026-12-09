<?php
/* ═══════════════════════════════════════════════════════════
 * 🤖 OrchestrateService · Agent 编排最小闭环（P0-2 · 2026-10-16 · 基如山位）
 * 闭环：一句话 → LLM 拆解任务卡草案（schema 锚定 A1）→ 人确认 → 逐卡串行执行（复用 agent run）→ 汇总回显 → 留痕
 * 铁律：AI 只出草案（拆解=草案，执行须人确认）；执行零直写业务库；串行，前卡失败后卡暂停；
 *       A1 schema 锚定 / A2 降级 intent/parse / A5 复用执行链自带留痕
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class OrchestrateService
{
    /** ② 拆解：一句话 → 任务卡草案。LLM 主路（严格 JSON），不可达降级 intent/parse 规则式（A2） */
    public static function plan(string $query, string $user): array
    {
        /* 🔧 #2 修复（2026-10-21）：plan 用到 AgentProfileService（智味镜像清单），
           此前只在 runCard 里 require ⇒ 浏览器首次调用 plan 时 Class not found → fatal → 前端"网络错误"
           （CLI 测试脚本自带了 require，掩盖了本缺陷——教训：验收须走真实 HTTP 入口）。 */
        require_once __DIR__ . '/AgentProfileService.php';
        $pdo = Database::pdo();
        $agents = $pdo->query("SELECT code,name,domain,role,prompt,owner FROM agent_defs WHERE enabled=1 ORDER BY domain,id")->fetchAll(PDO::FETCH_ASSOC);
        if (!$agents) { return ['ok' => false, 'error' => '无可用智能体']; }

        /* 🌐 P0-8b #2（2026-10-20）：跨系统问答 v1——拆解器清单扩容为【本地 + 智味镜像】，
           agent_code 支持 code@engine（runCard 已按引擎路由，P0-5 A-③）。
           智味不可达 ⇒ 镜像组为空 ⇒ 拆解器自然只选本地（兜底 ④）。 */
        $remote = AgentProfileService::remoteAgentList('zhiwei');
        $remoteCodes = [];
        foreach ($remote as $r) {
            $remoteCodes[(string) $r['code']] = true;
            $agents[] = ['code' => $r['code'] . '@zhiwei', 'name' => '[智味] ' . $r['name'], 'domain' => $r['domain'] ?: '智味', 'role' => (string) ($r['role'] ?? ''), 'prompt' => '', 'owner' => '智味·待指派'];
        }

        /* 主路：LLM 拆解（schema 锚定） */
        $agentList = implode("\n", array_map(fn($a) => "- {$a['code']}｜{$a['name']}｜域:{$a['domain']}｜职责:" . mb_substr((string)($a['role'] ?: mb_substr((string)$a['prompt'], 0, 60) ?: $a['name']), 0, 60), $agents));
        $sys = "你是任务编排器。把用户的一句话拆成 1~5 张任务卡，交给合适的智能体串行执行。\n"
            . "可用智能体（code｜名称｜域｜职责）：\n{$agentList}\n"
            . "只输出 JSON，格式：{\"cards\":[{\"seq\":1,\"agent_code\":\"code\",\"task\":\"具体任务描述\",\"expect\":\"预期产出\"}]}\n"
            . "规则：每张卡 agent_code 必须取自上面列表（含带 @zhiwei 后缀的跨引擎智能体）；"
            . "跨系统问题（涉及库存/生产/质量等智味域数据）优先选智味员工；任务描述具体可执行；不确定就少拆卡（宁缺毋滥）。";
        $cards = null;
        try {
            /* 🩺 纠偏④（2026-10-23）：改走 askAny——池内 fallback（单模型偶发超时不影响拆解） */
            $r = ModelRouter::askAny('llm', [
                ['role' => 'system', 'content' => "<<<SYS>>>{$sys}<<</SYS>>"],
                ['role' => 'user', 'content' => $query],
            ], ['temperature' => 0.3, 'max_tokens' => 1200]);
            $ans = is_array($r) ? ($r['content'] ?? null) : null;
            if ($ans !== null) {
                $j = json_decode(self::extractJson((string) $ans), true);
                if (is_array($j) && !empty($j['cards']) && is_array($j['cards'])) { $cards = $j['cards']; }
            }
        } catch (Throwable $e) { /* 降级 */ }

        $source = 'llm';
        if (!is_array($cards)) {
            /* A2 降级：intent/parse 规则式 → 单卡兜底（brain 通用） */
            $cards = self::fallbackPlan($query, $agents);
            $source = 'fallback';
        }

        /* 写入闸：agent_code 必须 enabled，非法卡剔除（N5 家族同款） */
        $valid = [];
        $seq = 1; $dropped = [];
        $forceRemote = preg_match('/跨系统|跨引擎|智味/u', $query) === 1;
        foreach ($cards as $c) {
            $code = trim((string) ($c['agent_code'] ?? ''));
            $task = trim((string) ($c['task'] ?? ''));
            if ($code === '' || $task === '') { continue; }
            if ($forceRemote && strpos($code, '@') === false && isset($remoteCodes[$code])) {
                $code .= '@zhiwei';
            }
            $hit = null;
            foreach ($agents as $a) { if ($a['code'] === $code) { $hit = $a; break; } }
            if (!$hit) { $dropped[] = $code; continue; }
            $valid[] = ['seq' => $seq++, 'agent_code' => $code, 'agent_name' => (string) $hit['name'], 'owner' => (string) ($hit['owner'] ?? ''), 'task' => mb_substr($task, 0, 500), 'expect' => mb_substr(trim((string) ($c['expect'] ?? '')), 0, 300)];
        }
        if (!$valid) { return ['ok' => false, 'error' => '未能拆出有效任务卡（无匹配智能体）']; }
        return ['ok' => true, 'cards' => $valid, 'source' => $source, 'dropped' => $dropped];
    }

    /** A2 降级：规则式单卡（brain 通用智能体兜底） */
    private static function fallbackPlan(string $query, array $agents): array
    {
        $wantRemote = preg_match('/跨系统|跨引擎|智味/u', $query) === 1;
        $target = $wantRemote ? 'brain@zhiwei' : 'brain';
        $pick = null;
        foreach ($agents as $a) { if ($a['code'] === $target) { $pick = $a; break; } }
        if (!$pick && $agents) { $pick = $agents[0]; }
        return $pick ? [['seq' => 1, 'agent_code' => $pick['code'], 'task' => $query, 'expect' => '直接回答']] : [];
    }

    /** 从 LLM 输出抽 JSON（容忍 ```json 包裹） */
    private static function extractJson(string $s): string
    {
        if (preg_match('/\{[\s\S]*\}/', $s, $m)) { return $m[0]; }
        return $s;
    }

    /** ③ 确认并执行：draft → confirmed → 逐卡串行跑 → done/paused。零直写业务库，只回显。 */
    public static function confirmAndRun(int $id, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM agent_tasks WHERE id=?'); $st->execute([$id]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { return ['ok' => false, 'error' => '任务不存在']; }
        if ($t['status'] !== 'draft') { return ['ok' => false, 'error' => '状态机防跳步：仅 draft 可确认执行（当前 ' . $t['status'] . '）']; }
        $cards = json_decode((string) $t['cards_json'], true) ?: [];
        if (!$cards) { return ['ok' => false, 'error' => '任务卡为空']; }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare("UPDATE agent_tasks SET status='running', confirmed_at=? WHERE id=?")->execute([$now, $id]);
        return self::runChain($id, $t, $cards, $user, 0, []);
    }

    /** 🧩 统一执行器（纠偏F/G/H）：从 startSeq 起串行执行；每卡「校验→重试(max2,退避)」；产出交付物；
     *  失败记录 last_seq（供断点续做）。confirmAndRun 与 resumeTask 共用。 */
    private static function runChain(int $id, array $t, array $cards, string $user, int $startSeq = 0, array $prior = []): array
    {
        /* 🔒 SQLite 锁纪律（P0-2 实测）：执行期不得持有本进程写连接 */
        $pdo = null;
        Database::closeForOrchestrate();
        $results = []; $failed = null; $retryTotal = 0; $failedSeq = 0;
        $t0 = microtime(true);
        $started = false;
        foreach ($cards as $c) {
            $seq = (int) ($c['seq'] ?? 0);
            if ($startSeq > 0 && $seq < $startSeq && !$started) { continue; }   /* 断点：跳过已完成卡 */
            $started = true;
            $attempt = 0;
            $attempts = [];
            while (true) {
                $cTry = $c;
                if ($prior) {
                    $cTry['task'] .= "\n\n" . self::priorContext($prior)
                        . "\n请基于以上真实回传继续；**已有失败的做法不要重复**；若信息不足必须明确说明，不得臆造。";
                }
                /* 🧠 2026-12-09：重试时把上一轮失败原因喂回去（而非原样重跑同一 prompt —— 那只是抽奖） */
                if ($attempts) {
                    $lastA = $attempts[count($attempts) - 1];
                    $issLast = (array) ($lastA['issues'] ?? []);
                    $cTry['task'] .= "\n\n【你上一次尝试未通过校验（第 " . (int) ($lastA['attempt'] ?? 0) . " 次）】"
                        . ($issLast ? ('问题：' . mb_substr(implode('；', $issLast), 0, 600)) : '输出为空或不合格')
                        . "\n请针对上述问题修正后重新作答，不要重复上次的做法。";
                }
                $tCard = microtime(true);
                $r = self::runCard($cTry, $user);
                $r['duration_ms'] = (int) ((microtime(true) - $tCard) * 1000);
                require_once __DIR__ . '/ValidatorService.php';
                $v = ValidatorService::validate($cTry, $r, $attempt > 0);   /* 重试时加语义校验（省 token） */
                $r['validation'] = $v;
                $attempts[] = ['attempt' => $attempt + 1, 'ok' => !empty($r['ok']) && !empty($v['ok']), 'issues' => $v['issues']];
                if (!empty($r['ok']) && !empty($v['ok'])) {
                    $r['attempts'] = $attempts;
                    $results[] = $r;
                    $prior[] = $r;
                    break;
                }
                if ($attempt >= 2) {   /* 重试预算：max 2 次 */
                    $r['attempts'] = $attempts;
                    if (empty($r['ok'])) { $r['validation'] = $v; }
                    $results[] = $r;
                    $prior[] = $r;   /* 🧠 2026-12-09：失败卡也进上下文（供 resume 时后继卡看见"这条栽过"） */
                    $failed = $c;
                    $failedSeq = $seq;
                    break;
                }
                $attempt++;
                $retryTotal++;
                usleep(800000 * $attempt);   /* 指数退避（0.8s / 1.6s） */
            }
            if ($failed) { break; }
        }
        $chainMs = (int) ((microtime(true) - $t0) * 1000);
        $final = $failed ? 'paused' : 'done';
        /* 🌐 联合摘要 */
        $digestParts = [];
        $lastResult = $results ? $results[count($results) - 1] : null;
        if (count($results) > 1 && is_array($lastResult) && !empty($lastResult['ok']) && trim((string) ($lastResult['answer'] ?? '')) !== '') {
            $answerDigest = '最终卡结论：' . mb_substr(trim((string) $lastResult['answer']), 0, 500);
        } else {
            foreach ($results as $r) {
                if (!empty($r['ok']) && trim((string) ($r['answer'] ?? '')) !== '') {
                    $digestParts[] = ($r['agent_name'] ?: $r['agent_code']) . '：' . mb_substr(trim((string) $r['answer']), 0, 80);
                }
            }
            $answerDigest = $digestParts ? implode('｜', $digestParts) : '';
        }
        /* 📦 交付物（纠偏G）：done=结果摘要；paused=部分交付 + 断点位置 */
        $deliverable = [
            'type' => $failed ? 'partial' : 'digest',
            'title' => mb_substr((string) ($t['summary'] ?? ''), 0, 120),
            'summary' => mb_substr($answerDigest, 0, 1500),
            'cards_done' => count(array_filter($results, fn($x) => !empty($x['ok']))),
            'cards_total' => count($cards),
            'chain_ms' => $chainMs,
            'failed_seq' => $failedSeq,
            'generated_at' => date('Y-m-d H:i:s'),
        ];
        $pdo2 = Database::pdo();
        $failClass = '';
        $pauseReason = '';
        if ($failed) {
            $lastR = $results ? $results[count($results) - 1] : [];
            $failClass = (string) ($lastR['fail_class'] ?? 'unknown');
            $vIssues = (array) (($lastR['validation']['issues'] ?? []) ?: []);
            $pauseReason = '卡 ' . (int) $failed['seq'] . '（' . $failed['agent_code'] . '）失败[' . $failClass . ']：'
                . mb_substr((string) ($lastR['error'] ?? '未知'), 0, 160)
                . ($vIssues ? '；校验：' . mb_substr(implode('；', $vIssues), 0, 160) : '')
                . '；已重试 ' . $retryTotal . ' 次';
        }
        $pdo2->prepare("UPDATE agent_tasks SET status=?, result_json=?, finished_at=?, fail_class=?, pause_reason=?,
                deliverable_json=?, last_seq=?, retry_count=retry_count+? WHERE id=?")
            ->execute([$final, json_encode($results, JSON_UNESCAPED_UNICODE), date('Y-m-d H:i:s'), $failClass, $pauseReason,
                json_encode($deliverable, JSON_UNESCAPED_UNICODE), $failedSeq, $retryTotal, $id]);
        /* 失败 → 统一异常推送 */
        if ($failed) {
            try {
                require_once __DIR__ . '/AutoException.php';
                AutoException::raise('orchestrate', 'agent_tasks', $id, 'red',
                    '作业链中断：' . mb_substr((string) ($t['summary'] ?? ''), 0, 60), $pauseReason, $user);
            } catch (Throwable $e) {}
        }
        try {
            require_once __DIR__ . '/EventBus.php';
            EventBus::publish('agent.task.executed', 'agent_tasks', $id, ['summary' => ($t['summary'] ?? ''), 'cards' => count($results), 'final' => $final, 'chain_ms' => $chainMs, 'retry' => $retryTotal], $user, 'user');
        } catch (Throwable $e) {}
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('update', 'agent_tasks', $id, "编排执行：{$t['summary']} · 卡 " . count($results) . '/' . count($cards) . " · 终态 {$final} · 重试 {$retryTotal} · 耗时 {$chainMs}ms", ['module' => 'agent:orchestrate']);
        } catch (Throwable $e) {}
        try {
            require_once __DIR__ . '/DecisionTraceService.php';
            DecisionTraceService::record(
                'agent_task', $id,
                array_map(fn($c) => (string) ($c['agent_code'] ?? '') . ':' . mb_substr((string) ($c['task'] ?? ''), 0, 60), $cards),
                'final=' . $final . ($retryTotal > 0 ? ' retry=' . $retryTotal : ''),
                $failed ? ('中断[' . $failClass . ']：' . mb_substr($pauseReason, 0, 160)) : '',
                '编排串行执行（每卡校验+重试 max2）',
                $user, (int) ($t['intent_id'] ?? 0),
                mb_substr($answerDigest, 0, 400), 'chain_ms=' . $chainMs
            );
        } catch (Throwable $e) {}
        return ['ok' => true, 'status' => $final, 'results' => $results, 'total' => count($cards), 'executed' => count($results),
            'chain_ms' => $chainMs, 'answer_digest' => $answerDigest, 'deliverable' => $deliverable, 'retry_count' => $retryTotal, 'last_seq' => $failedSeq];
    }

    /**
     * 🧠 前序卡上下文拼装（2026-12-09「Mask, Don't Remove」落地）
     * 依据：阿里云 Aivis 经验（外部文章已核实适用）——**不要删除模型的完整探索历史**，
     *   连未被采纳的错误尝试也要保留，否则模型会"学"到自己没做就得出答案，继续编。
     * 本方法把成功卡与失败卡一并渲染：成功给答案摘要，失败给 fail_class + 校验问题 + "勿重复"。
     * 独立成方法的原因：可被探针直接验证（不需要真跑 LLM）。
     */
    public static function priorContext(array $prior): string
    {
        $parts = [];
        foreach ($prior as $p) {
            if (!is_array($p)) { continue; }
            $seqP = (int) ($p['seq'] ?? 0);
            $agP = (string) ($p['agent_code'] ?? '');
            if (!empty($p['ok'])) {
                $parts[] = '卡' . $seqP . '（' . $agP . '）回传：' . mb_substr(trim((string) ($p['answer'] ?? '')), 0, 3000);
                continue;
            }
            $issP = (array) (($p['validation']['issues'] ?? []) ?: []);
            $parts[] = '卡' . $seqP . '（' . $agP . '）**已尝试且失败**[' . (string) ($p['fail_class'] ?? 'unknown') . ']：'
                . mb_substr(trim((string) ($p['error'] ?? '')), 0, 400)
                . ($issP ? ('；校验未过：' . mb_substr(implode('；', $issP), 0, 400)) : '')
                . ' —— 不要重复同样做法';
        }
        return "【前序卡真实回传（只读上下文，含失败尝试）】\n" . implode("\n", $parts);
    }

    /** 🔁 断点续做（纠偏H）：paused 任务从失败卡续跑；已完成卡结果作为 prior 上下文 */
    public static function resumeTask(int $id, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM agent_tasks WHERE id=?'); $st->execute([$id]);
        $t = $st->fetch(PDO::FETCH_ASSOC);
        if (!$t) { return ['ok' => false, 'error' => '任务不存在']; }
        if ($t['status'] !== 'paused') { return ['ok' => false, 'error' => '仅 paused 任务可续做（当前 ' . $t['status'] . '）']; }
        $cards = json_decode((string) $t['cards_json'], true) ?: [];
        $prev = json_decode((string) $t['result_json'], true) ?: [];
        /* 🧠 2026-12-09：续做时**成功与失败的卡都带进上下文**（失败卡标 fail_class + 校验问题），
           原实现只挑 ok 的 —— 正是"把错误尝试删掉"的病灶。 */
        $prior = [];
        foreach ($prev as $r) { if (is_array($r) && isset($r['seq'])) { $prior[] = $r; } }
        $startSeq = (int) ($t['last_seq'] ?? 0);
        $pdo->prepare("UPDATE agent_tasks SET status='running', resumed_count=resumed_count+1 WHERE id=?")->execute([$id]);
        $res = self::runChain($id, $t, $cards, $user, $startSeq, $prior);
        $res['resumed_from'] = $startSeq;
        return $res;
    }

    /** 📊 P0-6 D 基线账：自动化率 / 时效 / 异常拦截数（口径=agent_tasks 聚合，无基线不标已落地） */
    public static function stats(): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status IN ('done','paused')")->fetchColumn();
        $done = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status='done'")->fetchColumn();
        $exceptions = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status='exception'")->fetchColumn();
        $resolved = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status='exception' AND finished_at<>''")->fetchColumn();
        /* 时效：done 任务的确认→完成平均毫秒（SQLite julianday 差 ×86400000） */
        $avgMs = 0;
        try {
            $v = $pdo->query("SELECT AVG((julianday(finished_at)-julianday(confirmed_at))*86400000) FROM agent_tasks WHERE status='done' AND confirmed_at<>'' AND finished_at<>''")->fetchColumn();
            $avgMs = $v !== null ? (int) round((float) $v) : 0;
        } catch (Throwable $e) { $avgMs = 0; }
        return [
            'chains' => $total,
            'auto_rate' => $total > 0 ? round($done / $total * 100, 1) : 0.0,   /* 自动化率=无人工介入完成占比（%） */
            'avg_ms' => $avgMs,                                                   /* 平均链时效 */
            'exceptions' => $exceptions, 'resolved' => $resolved,                 /* 异常拦截/已复核 */
        ];
    }

    /** 📐 纠偏②（2026-10-23）：价值链四指标——常态化调用率 / 建议采纳率 / 人工接管率 / 时效（口径随值返回，禁无口径报数）
     *  数据源全部为现有表聚合（零新表）；口径是"代理指标"，不是财务口径——见每项 definition。 */
    public static function metrics(): array
    {
        $pdo = Database::pdo();
        $def = [];
        /* ① 常态化调用率：近 14 天有编排执行的天数占比（代理：天级活跃度） */
        $days = 0;
        try { $days = (int) $pdo->query("SELECT COUNT(DISTINCT substr(created_at,1,10)) FROM agent_tasks WHERE status IN ('done','paused') AND created_at >= datetime('now','-14 day')")->fetchColumn(); } catch (Throwable $e) {}
        $def['active_day_rate'] = ['value' => round($days / 14 * 100, 1), 'raw' => $days, 'unit' => '%',
            'definition' => '近14天有执行的天数/14（代理"常态化"，非业务调用频次）'];
        /* ② 活跃员工率：近 7 天参与过执行的员工数 / 启用员工数 */
        $totalAgents = (int) $pdo->query("SELECT COUNT(*) FROM agent_defs WHERE enabled=1")->fetchColumn();
        $used = [];
        try {
            $st = $pdo->query("SELECT result_json FROM agent_tasks WHERE created_at >= datetime('now','-7 day') AND result_json<>''");
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rj) {
                $arr = json_decode((string) $rj, true) ?: [];
                foreach ($arr as $r) { if (!empty($r['agent_code'])) { $used[(string) $r['agent_code']] = true; } }
            }
        } catch (Throwable $e) {}
        $def['agent_coverage'] = ['value' => $totalAgents > 0 ? round(count($used) / $totalAgents * 100, 1) : 0.0,
            'raw' => count($used) . '/' . $totalAgents, 'unit' => '%', 'definition' => '近7天被编排调用过的员工/启用员工'];
        /* ③ 🔴 T14（2026-10-27 评审纠偏）：原名 accept_rate /「建议采纳率」是**误导**——
               agent_experiences.feedback=accepted 由 FlowAgentService 按 **AI 自己的核验灯色**写入
               （green→accepted），**不是人采纳**（评审拦下："87.5% 采纳率"实为 AI 自评绿率）。
               现拆两个口径，名字与写入方一一对应，禁止再混用。 */
        $expTotal = (int) $pdo->query("SELECT COUNT(*) FROM agent_experiences")->fetchColumn();
        $expAcc = (int) $pdo->query("SELECT COUNT(*) FROM agent_experiences WHERE feedback='accepted'")->fetchColumn();
        $def['ai_self_check_green_rate'] = ['value' => $expTotal > 0 ? round($expAcc / $expTotal * 100, 1) : 0.0,
            'raw' => $expAcc . '/' . $expTotal, 'unit' => '%',
            'definition' => 'AI 自检绿灯占比（agent_experiences.feedback=accepted，写入方=FlowAgentService 按 AI 核验等级；非人采纳）'];
        /* ③b 真·人采纳率：只认 adoption_log（人点"采纳"留痕），无记录即 0，不拿 AI 自评顶替 */
        $adoptN = (int) $pdo->query("SELECT COUNT(*) FROM adoption_log WHERE user_name<>'' AND user_name<>'system'")->fetchColumn();
        $adoptAcc = (int) $pdo->query("SELECT COUNT(*) FROM adoption_log WHERE action='accepted' AND user_name<>'' AND user_name<>'system'")->fetchColumn();
        $def['human_adoption_rate'] = ['value' => $adoptN > 0 ? round($adoptAcc / $adoptN * 100, 1) : 0.0,
            'raw' => $adoptAcc . '/' . $adoptN, 'unit' => '%',
            'confidence' => $adoptN >= 5 ? 'ok' : 'insufficient_sample',
            'definition' => '真·人采纳率（adoption_log 中由人写入的 accepted 占比；样本<5 时 confidence=insufficient_sample，不得对外引用）'];
        /* ④ 人工接管率：暂停链/(完成+暂停)——AI 未能走完需人介入的代理指标 */
        $doneN = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status='done'")->fetchColumn();
        $pauseN = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status='paused'")->fetchColumn();
        $def['takeover_rate'] = ['value' => ($doneN + $pauseN) > 0 ? round($pauseN / ($doneN + $pauseN) * 100, 1) : 0.0,
            'raw' => $pauseN . '/' . ($doneN + $pauseN), 'unit' => '%', 'definition' => '暂停链/(完成+暂停)（代理"人工接管"，非审批退回）'];
        /* ⑤ 时效：完成链平均毫秒 */
        $avgMs = 0;
        try { $v = $pdo->query("SELECT AVG((julianday(finished_at)-julianday(confirmed_at))*86400000) FROM agent_tasks WHERE status='done' AND confirmed_at<>'' AND finished_at<>''")->fetchColumn(); $avgMs = $v !== null ? (int) round((float) $v) : 0; } catch (Throwable $e) {}
        $def['avg_ms'] = ['value' => $avgMs, 'unit' => 'ms', 'definition' => '完成链 确认→完成 平均耗时'];
        /* ⑥ 失败分类分布（纠偏④配套） */
        $fc = [];
        try { foreach ($pdo->query("SELECT fail_class, COUNT(*) c FROM agent_tasks WHERE fail_class<>'' GROUP BY fail_class ORDER BY c DESC") as $r) { $fc[$r['fail_class']] = (int) $r['c']; } } catch (Throwable $e) {}
        $def['fail_classes'] = ['value' => $fc, 'definition' => '失败分类计数（auth/timeout/unreachable/llm_unavailable/json_parse/config/server_error/unknown）'];
        /* ⑦ 问责覆盖率：owner 已指派（非空且非"待指派"）的员工占比 */
        $ownN = (int) $pdo->query("SELECT COUNT(*) FROM agent_defs WHERE enabled=1 AND owner<>'' AND owner<>'待指派'")->fetchColumn();
        $def['owner_coverage'] = ['value' => $totalAgents > 0 ? round($ownN / $totalAgents * 100, 1) : 0.0,
            'raw' => $ownN . '/' . $totalAgents, 'unit' => '%', 'definition' => '已指派责任人的启用员工/启用员工'];
        /* ⑧ 闭环 KPI（纠偏J·战略复盘三）：完成率 / 重试成功率 / 续做率 */
        $def['completion_rate'] = ['value' => ($doneN + $pauseN) > 0 ? round($doneN / ($doneN + $pauseN) * 100, 1) : 0.0,
            'raw' => $doneN . '/' . ($doneN + $pauseN), 'unit' => '%', 'definition' => 'done/(done+paused)——文章唯一北极星指标'];
        $retryTasks = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE retry_count>0")->fetchColumn();
        $retryOk = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE retry_count>0 AND status='done'")->fetchColumn();
        $def['retry_success_rate'] = ['value' => $retryTasks > 0 ? round($retryOk / $retryTasks * 100, 1) : 0.0,
            'raw' => $retryOk . '/' . $retryTasks, 'unit' => '%', 'definition' => '发生过重试且最终 done/发生过重试（校验+重试有效性）'];
        $resumedTasks = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE resumed_count>0")->fetchColumn();
        $resumedOk = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE resumed_count>0 AND status='done'")->fetchColumn();
        $def['resume_rate'] = ['value' => $resumedTasks > 0 ? round($resumedOk / $resumedTasks * 100, 1) : 0.0,
            'raw' => $resumedOk . '/' . $resumedTasks, 'unit' => '%', 'definition' => '断点续做后 done/续做过（续做有效率）'];
        /* ⑨ Evals 闭环（纠偏L2 · 战略复盘五）：结果回填覆盖率（无结果=无法校准） */
        $traceTotal = (int) $pdo->query("SELECT COUNT(*) FROM decision_trace")->fetchColumn();
        $traceOut = (int) $pdo->query("SELECT COUNT(*) FROM decision_trace WHERE outcome<>''")->fetchColumn();
        $def['eval_coverage'] = ['value' => $traceTotal > 0 ? round($traceOut / $traceTotal * 100, 1) : 0.0,
            'raw' => $traceOut . '/' . $traceTotal, 'unit' => '%', 'definition' => '有结果回填的轨迹/全部轨迹（Evals 覆盖率）'];
        $doneTasks = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status='done'")->fetchColumn();
        $doneWithOutcome = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks t WHERE t.status='done' AND EXISTS (SELECT 1 FROM decision_trace d WHERE d.subject_type='agent_task' AND d.subject_id=t.id AND d.outcome<>'')")->fetchColumn();
        $def['task_outcome_rate'] = ['value' => $doneTasks > 0 ? round($doneWithOutcome / $doneTasks * 100, 1) : 0.0,
            'raw' => $doneWithOutcome . '/' . $doneTasks, 'unit' => '%', 'definition' => '完成且已回填业务结果的链/完成链'];
        /* ⑩ N5 生产级三阈值（纠偏N5 · 战略复盘七） */
        $tasks = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks")->fetchColumn();
        $exc = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status IN ('exception','paused')")->fetchColumn();
        $since30 = date('Y-m-d H:i:s', time() - 30 * 86400);
        $users = (int) $pdo->query("SELECT COUNT(*) FROM portal_users")->fetchColumn();
        $mau = (int) $pdo->query("SELECT COUNT(DISTINCT user_name) FROM operation_log WHERE created_at>=" . $pdo->quote($since30))->fetchColumn();
        $def['mau_rate'] = ['value' => $users > 0 ? round($mau / $users * 100, 1) : 0.0,
            'raw' => $mau . '/' . $users, 'unit' => '%', 'definition' => '近30天有操作的去重用户/全部用户（阈值≥70%）', 'threshold' => 70];
        $doneN = (int) $pdo->query("SELECT COUNT(*) FROM agent_tasks WHERE status='done'")->fetchColumn();
        $autoDen = $doneN + $exc;
        $def['auto_complete_rate'] = ['value' => $autoDen > 0 ? round($doneN / $autoDen * 100, 1) : 0.0,
            'raw' => $doneN . '/' . $autoDen, 'unit' => '%', 'definition' => 'done/(done+接管)（阈值≥75%；接管=exception+paused）', 'threshold' => 75];
        $def['takeover_rate_threshold'] = ['value' => $tasks > 0 ? round(($exc) / $tasks * 100, 1) : 0.0,
            'raw' => $exc . '/' . $tasks, 'unit' => '%', 'definition' => 'exception+paused/全部任务（阈值<20%）', 'threshold' => 20];
        $valueTotal = (float) $pdo->query("SELECT COALESCE(SUM(amount),0) FROM value_records")->fetchColumn();
        $def['value_total'] = ['value' => round($valueTotal, 2), 'unit' => '元', 'raw' => (string) $pdo->query("SELECT COUNT(*) FROM value_records")->fetchColumn() . ' 笔',
            'definition' => '避免损失合计（元，须有 evidence+baseline）'];
        $shadowReady = (int) $pdo->query("SELECT COUNT(DISTINCT action_id) FROM shadow_runs")->fetchColumn();
        $def['shadow_actions'] = ['value' => $shadowReady, 'unit' => '个', 'definition' => '已有影子记录的动作数（样本≥5 且一致率≥90% 才放权）'];
        return ['ok' => true, 'metrics' => $def, 'generated_at' => date('Y-m-d H:i:s')];
    }

    /** 单卡执行：内部复用 agent run 同一执行逻辑（routes/models.php /api/agent/run）。
     *  🧑‍💼 P0-5 A-③：agent_code 支持 code@engine 跨引擎（EngineAuth 签名直调对侧端口）；
     *  鉴权双通道：有用户会话（生产·浏览器触发）带 cookie；否则 EngineAuth 服务端签名（P0-2 L3 实测教训）。 */
    private static function runCard(array $c, string $user): array
    {
        require_once __DIR__ . '/AgentProfileService.php';
        $bind = AgentProfileService::parseBind($c['agent_code']);
        $engine = $bind['engine'];
        $port = AgentProfileService::ENGINES[$engine];
        $runPath = '/api/agent/run';
        $payload = json_encode(['agent' => $bind['code'], 'message' => $c['task']], JSON_UNESCAPED_UNICODE);
        $headers = ['Content-Type: application/json'];
        $hasSession = !empty($_SESSION['portal_user']);
        $cookie = '';
        if ($bind['local']) {
            /* 仅本地复用会话；跨引擎绝不转发 Cookie，否则同一 PHPSESSID 会话锁会自我死锁 */
            if ($hasSession) {
                foreach ($_COOKIE ?: [] as $k => $v) { $cookie .= $k . '=' . $v . '; '; }
                if ($cookie !== '') { $headers[] = 'Cookie: ' . $cookie; }
            }
            if (!$hasSession || $cookie === '') {
                require_once __DIR__ . '/EngineAuth.php';
                foreach (EngineAuth::signHeaders('POST', $runPath, $payload) as $hk => $hv) { $headers[] = "$hk: $hv"; }
            }
        } else {
            /* 跨引擎：只发 EngineAuth 签名，不带本地会话 Cookie */
            require_once __DIR__ . '/EngineAuth.php';
            foreach (EngineAuth::signHeaders('POST', $runPath, $payload) as $hk => $hv) { $headers[] = "$hk: $hv"; }
        }
        $ch = curl_init("http://127.0.0.1:$port$runPath");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 210,
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $j = json_decode((string) $raw, true);
        if ($err || $http !== 200 || !is_array($j) || empty($j['ok'])) {
            $errTxt = is_array($j['error'] ?? null) ? json_encode($j['error'], JSON_UNESCAPED_UNICODE) : (string) ($j['error'] ?? ($err ?: "HTTP {$http}"));
            return ['seq' => $c['seq'], 'agent_code' => $c['agent_code'], 'agent_name' => ($c['agent_name'] ?? $c['agent_code']), 'owner' => (string) ($c['owner'] ?? ''), 'ok' => false, 'error' => $errTxt,
                'fail_class' => self::classifyFail($errTxt, $http)];   /* 🩺 纠偏④：失败分类（可度量） */
        }
        $label = $c['agent_name'] ?? ($bind['local'] ? $bind['code'] : ('[智味] ' . $bind['code']));
        return ['seq' => $c['seq'], 'agent_code' => $c['agent_code'], 'agent_name' => $label, 'owner' => (string) ($c['owner'] ?? ''), 'task' => $c['task'], 'ok' => true, 'answer' => (string) ($j['answer'] ?? ''), 'model' => (string) ($j['model'] ?? ''), 'expect' => (string) ($c['expect'] ?? '')];
    }

    /** 🩺 纠偏④（2026-10-23）：失败分类——LLM 不可达/超时/鉴权/解析/配置/服务端/未知（判据可复跑） */
    private static function classifyFail(string $errTxt, int $http): string
    {
        $e = mb_strtolower($errTxt);
        if (strpos($e, 'noauth') !== false || $http === 401 || $http === 403) { return 'auth'; }
        if (strpos($e, 'timed out') !== false || strpos($e, 'timeout') !== false || $http === 0) { return 'timeout'; }
        if (strpos($e, 'resolve') !== false || strpos($e, 'refused') !== false || strpos($e, 'http 0') !== false) { return 'unreachable'; }
        if (strpos($e, '没有可用') !== false || strpos($e, '模型') !== false || strpos($e, 'llm') !== false) { return 'llm_unavailable'; }
        if (strpos($e, 'json') !== false || strpos($e, '解析') !== false) { return 'json_parse'; }
        if (strpos($e, '不存在') !== false || strpos($e, '未绑定') !== false || strpos($e, '未启用') !== false) { return 'config'; }
        if (strpos($e, '消息为空') !== false || strpos($e, '不能为空') !== false || strpos($e, '缺少') !== false) { return 'input'; }
        if ($http >= 500) { return 'server_error'; }
        return 'unknown';
    }

    /** 台账（🧑‍💼 P0-3 B-①：合并含数字员工节点的流程实例——只读互认，不互写状态） */
    public static function list(int $limit = 50): array
    {
        $pdo = Database::pdo();
        $rows = $pdo->prepare('SELECT id,summary,status,created_by,created_at,confirmed_at,finished_at,fail_class,pause_reason,retry_count,resumed_count,intent_id FROM agent_tasks ORDER BY id DESC LIMIT ?');
        $rows->execute([$limit]);
        $out = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[] = ['kind' => 'orchestrate'] + $r;
        }
        /* 含 agent 节点的流程实例（[流程] 前缀；agent 节点数>0 才显示——只认"有数字员工参与"的流程） */
        try {
            $st = $pdo->prepare("SELECT fi.id, fi.status, fi.created_by, fi.created_at, fd.name AS flow_name,
                    (SELECT COUNT(*) FROM flow_nodes fn WHERE fn.flow_id=fi.flow_id AND fn.node_type='agent') AS agent_nodes,
                    (SELECT fn2.node_name FROM flow_nodes fn2 WHERE fn2.flow_id=fi.flow_id AND fn2.node_type='agent' ORDER BY fn2.step LIMIT 1) AS agent_name
                FROM flow_instances fi JOIN flow_defs fd ON fd.id=fi.flow_id
                WHERE EXISTS (SELECT 1 FROM flow_nodes fn3 WHERE fn3.flow_id=fi.flow_id AND fn3.node_type='agent')
                ORDER BY fi.id DESC LIMIT ?");
            $st->execute([$limit]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $f) {
                $out[] = [
                    'kind' => 'flow', 'id' => (int) $f['id'],
                    'summary' => '[流程] ' . $f['flow_name'] . ' · 🤖 ' . (string) $f['agent_name'] . ' × ' . (int) $f['agent_nodes'],
                    'status' => (string) $f['status'], 'created_by' => (string) $f['created_by'],
                    'created_at' => (string) $f['created_at'], 'confirmed_at' => '', 'finished_at' => '',
                ];
            }
        } catch (Throwable $e) { /* flow 侧缺表等，编排台账不受影响 */ }
        return $out;
    }
}
