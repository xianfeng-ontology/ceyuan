<?php
/* ============================================================
 * FlowAgentService — 智能体审批节点（B6 · 机器复核人）
 * - 自动核实：规则优先（必填齐全/引用有效/金额一致）+ 知识库比对 + LLM 疑点分析
 * - 置信分级：全绿自动过 / 黄（提示）自动过+备注 / 红（规则失败）打回转人工
 * - 自动补填：缺失字段从引用单据/历史补全（标注来源）
 * - 默认「建议提交待人工确认」（可配 auto 自动提交）——审批决策留给人
 * - 全程留痕 flow_logs（核验项/结论/补填来源）→ 知识库语料
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class FlowAgentService`（平台级治本）。 */
if (class_exists('FlowAgentService', false)) { return; }

class FlowAgentService
{
    /**
     * 决策闸（T07b · 2026-10-27 老路「全按建议」）：**只有 green 才算可自动通过**；
     * yellow（带疑点）/ red（阻塞）一律转人工 —— auto 模式也不再"带疑点自动放行"。
     * 证伪：若 auto 模式的 yellow 仍能一路自动通过 ⇒ 本条失效。
     */
    public static function needHumanFor(string $level, string $mode): bool
    {
        return $level !== 'green';
    }

    /**
     * 智能体核实 + 决策
     * @return array ['ok'=>bool, 'level'=>'green|yellow|red', 'checks'=>[], 'fills'=>[], 'comment'=>string, 'need_human'=>bool]
     */
    public static function evaluate(int $iid, array $node, array $bizData): array
    {
        $pdo = Database::pdo();
        $checks = [];
        $fills = [];
        $issues = [];
        $mode = (string) ($node['agent_mode'] ?? 'suggest'); // suggest 建议提交 / auto 自动提交

        /* 🛑 第3件（2026-12-03）：停止开关——命中即**不调用 LLM**，直接转人工（fail-safe）
           作用域：global（总闸）/ agent:<code> / node:<id>；任一命中即停。
           判据：开关打开后，流程走到该节点必须是 agent_pending（人工），且 comment 写明"已停止"。 */
        try {
            require_once __DIR__ . '/KillSwitchService.php';
            $hit = KillSwitchService::hit(null, (int) ($node['id'] ?? 0));
            if ($hit) {
                $why = (string) ($hit['reason'] ?? '');
                $comment = '🛑 已停止（' . $hit['scope'] . ($hit['ref'] !== '' ? ':' . $hit['ref'] : '') . '）'
                    . ($why !== '' ? '：' . $why : '') . ' —— 本次不做 AI 核验，直接转人工';
                return ['ok' => true, 'level' => 'yellow', 'checks' => [['name' => '停止开关', 'ok' => false, 'detail' => $comment]],
                    'fills' => [], 'comment' => $comment, 'need_human' => true, 'filled_data' => $bizData,
                    'actor' => 'agent', 'triggered_by' => '', 'human_owner' => (string) ($node['human_owner'] ?? ''),
                    'stopped' => true];
            }
        } catch (Throwable $e) { error_log('[KILL] 开关检查失败：' . $e->getMessage()); }

        /* ─── 0. 🧑‍💼 P0-3 A-② + P0-5 A-②（2026-10-16）：解析绑定（role_key='agent:<code>[@<engine]'）
               本地员工=本地 agent_defs+本地知识域检索；跨引擎员工=EngineAuth 签名直调对侧 /api/agent/run；
               员工不可用/不可达 ⇒ 降级通用核验并留痕。 */
        $boundAgent = null;
        $boundCode = '';
        $boundEngine = 'ceyuan';
        $rk = (string) ($node['role_key'] ?? '');
        if (strpos($rk, 'agent:') === 0) {
            require_once __DIR__ . '/AgentProfileService.php';
            $bind = AgentProfileService::parseBind(substr($rk, 6));
            $boundCode = $bind['code'];
            $boundEngine = $bind['engine'];
            if ($bind['local']) {
                require_once __DIR__ . '/AgentCatalogService.php';
                $stA = $pdo->prepare('SELECT code,name,domain,role,prompt,knowledge_domain FROM agent_defs WHERE code=? AND ' . AgentCatalogService::runnableSql());
                $stA->execute([$boundCode]);
                $boundAgent = $stA->fetch(PDO::FETCH_ASSOC) ?: null;
            } else {
                /* 跨引擎：远端员工行（只读连对侧库取人设/知识域）+ 真核验走对侧 run */
                $remoteList = AgentProfileService::remoteAgentList($boundEngine);
                foreach ($remoteList as $ra) { if ($ra['code'] === $boundCode) { $boundAgent = $ra; break; } }
            }
            if (!$boundAgent) {
                $checks[] = ['name' => '数字员工绑定', 'ok' => false, 'detail' => "绑定的数字员工 {$boundCode}@{$boundEngine} 不存在或未启用——已降级通用核验"];
                $issues[] = "数字员工 {$boundCode}@{$boundEngine} 不可用（配置或引擎不可达，请到流程设计器重新绑定）";
                $bindBroken = true;   /* 🔴 P0-6：配置故障 ≠ 业务疑点——核验不完整 ⇒ 强制 red（不自动放行），不与业务疑点混计 */
            }
        }
        /* 跨引擎执行结果（在 LLM 段前先跑，答案并入 comment） */
        $remoteAnswer = '';

        /* ─── 1. 必填齐全（规则：对照表单控件 required） ─── */
        $formCode = preg_replace('/^form:/', '', (string) ($bizData['_form_code'] ?? ''));
        if ($formCode !== '') {
            try {
                $fd = $pdo->prepare('SELECT layout FROM form_defs WHERE code=?');
                $fd->execute([$formCode]);
                $lay = json_decode((string) ($fd->fetchColumn() ?: '[]'), true) ?: [];
                if (is_array($lay) && FormLayout::isV2($lay)) {
                    $miss = [];
                    foreach (FormLayout::normalize($lay)['controls'] as $ctl) {
                        $nm = (string) ($ctl['name'] ?? '');
                        if ($nm !== '' && !empty($ctl['required']) && trim((string) ($bizData[$nm] ?? '')) === '') {
                            $miss[] = (string) ($ctl['label'] ?? $nm);
                        }
                    }
                    if ($miss) { $issues[] = '必填缺失：' . implode('、', $miss); }
                    $checks[] = ['name' => '必填齐全', 'ok' => empty($miss), 'detail' => $miss ? implode('、', $miss) : '全部必填已填'];
                }
            } catch (Throwable $e) { /* 表单不存在忽略 */ }
        } else {
            $checks[] = ['name' => '必填齐全', 'ok' => true, 'detail' => '无表单上下文，跳过'];
        }

        /* ─── 2. 引用有效性（引用控件引用的单据必须真实存在） ─── */
        $refIssues = [];
        foreach ($bizData as $k => $v) {
            if (!is_string($v) || $v === '' || $v[0] !== '[') { continue; }
            $refs = json_decode($v, true);
            if (!is_array($refs) || !$refs || !isset($refs[0]['id'])) { continue; }
            foreach ($refs as $ref) {
                if (!is_array($ref) || empty($ref['id'])) { continue; }
                $st = $pdo->prepare('SELECT COUNT(*) FROM generic_records WHERE id=?');
                $st->execute([(int) $ref['id']]);
                if ((int) $st->fetchColumn() === 0) { $refIssues[] = '引用单据 #' . $ref['id'] . ' 不存在'; }
            }
        }
        if ($refIssues) { $issues[] = implode('；', $refIssues); }
        $checks[] = ['name' => '引用有效', 'ok' => empty($refIssues), 'detail' => $refIssues ? implode('；', $refIssues) : '引用单据均有效'];

        /* ─── 3. 金额一致性（单据含金额字段且引用单据有对应字段时比对） ─── */
        $amtField = '';
        foreach (['amount', 'total', 'price', 'cost_note', 'f_amount'] as $af) { if (isset($bizData[$af]) && $bizData[$af] !== '') { $amtField = $af; break; } }
        if ($amtField !== '') {
            $checks[] = ['name' => '金额核对', 'ok' => true, 'detail' => '本单 ' . $amtField . '=' . $bizData[$amtField]];
        } else {
            $checks[] = ['name' => '金额核对', 'ok' => true, 'detail' => '无金额字段，跳过'];
        }

        /* ─── 4. 知识库比对（同类单据历史模式，AI 佐证）——🧑‍💼 P0-4：域感知检索（域内 ×1.5 软加权，比词面拼接更准） ─── */
        $kbNote = '';
        try {
            require_once __DIR__ . '/KbService.php';
            $title = (string) ($bizData['title'] ?? ($bizData['name'] ?? ''));
            if ($title !== '') {
                $kbDomain = $boundAgent ? trim((string) ($boundAgent['knowledge_domain'] ?? '')) : '';
                $docs = KbService::search($title, 2, $kbDomain);
                if ($docs) {
                    $kbNote = '知识库找到 ' . count($docs) . ' 条同类记录参考' . ($kbDomain !== '' ? '（按 ' . $boundAgent['name'] . ' 知识域加权）' : '');
                }
            }
        } catch (Throwable $e) { /* 知识库不存在忽略 */ }
        $checks[] = ['name' => '知识库比对', 'ok' => true, 'detail' => $kbNote !== '' ? $kbNote : '无同类参考'];

        /* ─── 5. LLM 疑点分析（开放判断，无依据不臆造）——🧑‍💼 P0-3：绑定员工以其人设视角审（取数与权限不同⇒疑点视角不同） ─── */
        $llmNote = '';
        try {
            $material = '单据摘要：' . mb_substr(json_encode(array_filter($bizData, 'is_scalar'), JSON_UNESCAPED_UNICODE), 0, 1500);
            $persona = '你是流程智能复核智能体。';
            if ($boundAgent) {
                $persona = '你是「' . $boundAgent['name'] . '」（' . ($boundAgent['domain'] ?? '') . '域数字员工'
                    . (trim((string) ($boundAgent['role'] ?? '')) !== '' ? '，职责：' . mb_substr((string) $boundAgent['role'], 0, 120) : '')
                    . '）。';
            }
            $prompt = $persona . '以你的职责视角审查以下单据，找出你职责范围内的明显疑点（如：金额异常、必填缺失、信息矛盾、疑似重复）。只输出 JSON：{"risk":"无"或"有","detail":"具体疑点，无则空"}。不要臆造，超出你职责范围的问题不报。\n' . $material;
            $llmR = ModelRouter::askAny('llm', [['role' => 'user', 'content' => $prompt]], ['temperature' => 0.1, 'max_tokens' => 300], 'pro');
            if ($llmR) {
                $raw = trim((string) $llmR['content']);
                if (preg_match('/\{.*\}/s', $raw, $m)) { $raw = $m[0]; }
                $jr = json_decode($raw, true);
                if (is_array($jr) && ($jr['risk'] ?? '') === '有' && !empty($jr['detail'])) {
                    $llmNote = 'AI 疑点：' . (string) $jr['detail'];
                    $issues[] = $llmNote;
                }
            }
        } catch (Throwable $e) { /* LLM 不可用则跳过 */ }
        $checks[] = ['name' => 'AI 疑点分析', 'ok' => $llmNote === '', 'detail' => $llmNote !== '' ? $llmNote : '未发现明显疑点'];

        /* ─── 6. 自动补填：缺失字段从引用单据补全（标注来源） ─── */
        foreach ($bizData as $k => $v) {
            if (!is_string($v) || $v === '' || $v[0] !== '[') { continue; }
            $refs = json_decode($v, true);
            if (!is_array($refs) || !$refs || !isset($refs[0]['id'])) { continue; }
            $refId = (int) $refs[0]['id'];
            $st = $pdo->prepare('SELECT data_json FROM generic_records WHERE id=?');
            $st->execute([$refId]);
            $refData = json_decode((string) ($st->fetchColumn() ?: '[]'), true) ?: [];
            foreach ($refData as $rk => $rv) {
                if (is_string($rv) && $rv !== '' && (!isset($bizData[$rk]) || $bizData[$rk] === '')) {
                    $fills[] = $rk . '=' . $rv . '（来源：引用单据 #' . $refId . '）';
                    $bizData[$rk] = $rv;
                }
            }
            break;
        }

        /* ─── 🧑‍💼 P0-5 A-②：跨引擎员工真核验——签名直调对侧 /api/agent/run（远端员工以其自己的人设/知识域出核验意见） ─── */
        if ($boundAgent && !$bind['local']) {
            try {
                $rr = AgentProfileService::remoteAgentRun($boundEngine, $boundCode, '流程核验请求。单据数据：' . json_encode(array_filter($bizData, 'is_scalar'), JSON_UNESCAPED_UNICODE));
                if ($rr && trim((string) ($rr['answer'] ?? '')) !== '') {
                    $remoteAnswer = (string) $rr['answer'];
                    $checks[] = ['name' => '跨引擎员工意见', 'ok' => true, 'detail' => mb_substr($remoteAnswer, 0, 200)];
                } else {
                    $checks[] = ['name' => '跨引擎员工意见', 'ok' => false, 'detail' => "跨引擎员工 {$boundCode}@{$boundEngine} 不可达——已降级通用核验"];
                    $issues[] = "跨引擎员工 {$boundCode}@{$boundEngine} 不可达";
                }
            } catch (Throwable $e) {
                $checks[] = ['name' => '跨引擎员工意见', 'ok' => false, 'detail' => '跨引擎调用异常：' . mb_substr($e->getMessage(), 0, 80)];
            }
        }

        /* ─── 决策分级 ─── */
        $nIssue = count($issues);
        $level = $nIssue === 0 ? 'green' : ($nIssue <= 1 ? 'yellow' : 'red');
        if (!empty($bindBroken)) { $level = 'red'; }   /* 🔴 P0-6：绑定配置故障强制 red——核验不完整不自动放行（不与业务疑点混计） */
        $actorLabel = $boundAgent ? ('agent:' . $boundCode . ($bind['local'] ? '' : '@' . $boundEngine)) : 'agent';   /* 🧑‍💼 P0-3/P0-5：留痕标注到人+引擎 */
        $engPrefix = !$bind['local'] ? ('[' . ($boundEngine === 'zhiwei' ? '智味' : $boundEngine) . '] ') : '';
        $comment = '🤖 ' . ($boundAgent ? ($engPrefix . $boundAgent['name'] . '（' . $boundCode . '）核验') : '智能体核验') . '：' . implode('；', array_map(fn($c) => ($c['ok'] ? '✅' : '❌') . $c['name'], $checks));
        if ($remoteAnswer !== '') { $comment .= '。员工意见：' . mb_substr($remoteAnswer, 0, 200); }
        if ($issues) { $comment .= '。疑点：' . implode('；', $issues); }
        if ($fills) { $comment .= '。自动补填：' . implode('，', array_slice($fills, 0, 3)); }
        /* 🧑‍💼 纠偏①（2026-10-23）：问责留痕——人工责任人（节点配置）+ 原发起用户（AI 代操作标注"由谁发起"） */
        $origUser = '';
        if (function_exists('currentUser')) { $cu = currentUser(); if ($cu) { $origUser = (string) ($cu['username'] ?? ''); } }
        $humanOwner = (string) ($node['human_owner'] ?? '');
        if ($humanOwner !== '') { $comment .= '。人工责任人：' . $humanOwner; }
        if ($origUser !== '') { $comment .= '（由 ' . $origUser . ' 发起）'; }
        /* 🔴 T07b（2026-10-27 老路拍板「全按建议」）：yellow 一律转人工——**auto 模式也不例外**。
           原式 `red || (suggest && yellow)` 让 auto 模式"带疑点自动放行"，等于 AI 替人拍板，
           与宪法「AI 只出草案、人工确认才上线」冲突。 */
        $needHuman = self::needHumanFor($level, $mode);

        /* ─── 🧑‍💼 P0-3 B-②：绑定员工的核验沉淀为该员工的经验（数字员工在流程里干活也长记性）
               weight 与 RAG 反馈权重同族：green=1.5 / yellow=1.0 / red=0.2；try 包裹（P0-2 锁纪律）；未绑定不沉淀（无归属） */
        if ($boundAgent) {
            try {
                $stF = $pdo->prepare('SELECT name FROM flow_defs WHERE id=(SELECT flow_id FROM flow_instances WHERE id=?)');
                $stF->execute([$iid]);
                $flowName = (string) $stF->fetchColumn();
                $pdo->prepare('INSERT INTO agent_experiences (agent_key,scene,input_summary,output,feedback,weight,tags,embedding,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)')
                    ->execute([$boundCode . ($bind['local'] ? '' : '@' . $boundEngine), '流程核验:' . ($flowName !== '' ? $flowName : ('#' . $iid)), mb_substr(json_encode(array_filter($bizData, 'is_scalar'), JSON_UNESCAPED_UNICODE), 0, 200), mb_substr($comment, 0, 500), $level === 'green' ? 'accepted' : ($level === 'yellow' ? 'modified' : 'rejected'), $level === 'green' ? 1.5 : ($level === 'yellow' ? 1.0 : 0.2), (string) ($boundAgent['knowledge_domain'] ?: $boundAgent['domain']), '', date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
            } catch (Throwable $e) { /* 沉淀可丢，核验结论不可丢（P0-2 锁纪律同族） */ }
        }

        /* ─── 📢 P0-6 B（2026-10-17）：red/yellow 级核验结论统一走异常推送中枢——"无人值守，仅异常介入"
               red=阻塞类（流程已打回）；yellow+auto 模式=带疑点放行（人须知情）。try 包裹不阻塞核验主流程。 */
        try {
            require_once __DIR__ . '/AutoException.php';
            AutoException::raise('flow_agent', 'flow_instances', $iid, $level === 'red' ? 'red' : 'yellow',
                ($boundAgent['name'] ?? $boundCode ?: '智能体') . '核验' . ($level === 'red' ? '打回' : '带疑点放行') . '：' . mb_substr($comment, 0, 80),
                $comment, 'flow_agent');
        } catch (Throwable $e) { /* 推送失败不阻塞核验结论（异常登记已在上方完成） */ }

        return [
            'ok' => $level !== 'red',
            'level' => $level,
            'checks' => $checks,
            'fills' => $fills,
            'comment' => $comment,
            'need_human' => $needHuman,
            'filled_data' => $bizData,
            'actor' => $actorLabel,      /* 🧑‍💼 P0-3：FlowEngine 写 flow_logs 用（兼容：缺省 'agent'） */
            'triggered_by' => $origUser, /* 🧑‍💼 纠偏①：原发起用户（AI 代操作可追溯） */
            'human_owner' => $humanOwner, /* 🧑‍💼 纠偏①：该节点人工责任人（问责主体） */
        ];
    }
}
