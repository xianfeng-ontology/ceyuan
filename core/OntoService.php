<?php
/* ═══════════════════════════════════════════════════════════
 * 🔗 OntoService · 本体运行服务（K1 动作 / K2 关系 / K4 资产 / K5 校验）
 * 2026-10-24 · 基如山位 · 战略复盘四
 * 为什么：文章判据"能建模 ≠ 能运行"——对象必须有动作、关系必须可遍历、模型必须可校验可导出。
 * 铁律：动作执行只读/草案（不直写业务库）；导出只读；校验不改数据。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class OntoService
{
    /* ───────────── K5 一致性校验 ───────────── */
    public static function validate(): array
    {
        $pdo = Database::pdo();
        /* 对象集合 = entity_meta ∪ field_meta（field_meta 覆盖的真实实体也算已注册对象） */
        $objectSet = [];
        foreach ($pdo->query("SELECT entity FROM entity_meta") as $r) { $objectSet[(string) $r['entity']] = true; }
        $withFields = [];
        foreach ($pdo->query("SELECT DISTINCT entity FROM field_meta") as $r) { $withFields[(string) $r['entity']] = true; $objectSet[(string) $r['entity']] = true; }
        $issues = ['orphan_entity' => [], 'dangling_relation' => [], 'unimplemented_action' => [], 'stale_auto_relation' => [], 'alias_pending' => [], 'test_residue' => [], 'external_entity' => []];

        /* ① 孤儿对象：既无字段、也无表单绑定（真正没用的对象）；测试/探针实体单列告警，不算结构错误 */
        $withForms = [];
        foreach ($pdo->query("SELECT DISTINCT entity FROM form_defs WHERE entity<>''") as $r) { $withForms[(string) $r['entity']] = true; }
        $nameOf = [];
        $enabledMap = [];
        $sourceMap = [];
        foreach ($pdo->query("SELECT entity, name, enabled, source FROM entity_meta") as $r) {
            $nameOf[(string) $r['entity']] = (string) $r['name'];
            $enabledMap[(string) $r['entity']] = (int) $r['enabled'];
            $sourceMap[(string) $r['entity']] = (string) ($r['source'] ?? 'ceyuan');
        }
        $isTest = fn(string $e): bool => (bool) preg_match('/探针|可删|测试|验证|e2e|demo|probe/i', $e . ' ' . ($nameOf[$e] ?? ''));
        foreach (array_keys($objectSet) as $e) {
            if (!isset($withFields[$e]) && !isset($withForms[$e])) {
                if ($isTest($e)) { $issues['test_residue'][] = $e; }
                elseif (($sourceMap[$e] ?? 'ceyuan') !== 'ceyuan') { $issues['external_entity'][] = $e . '（' . ($sourceMap[$e] ?? '') . '）'; }   /* 跨引擎对象：定义在策元、数据在他引擎 */
                elseif (!empty($enabledMap[$e]) || !isset($enabledMap[$e])) { $issues['orphan_entity'][] = $e; }   /* 停用对象不计 */
            }
        }

        /* ② 断链关系（端点须在对象集合内；先按别名解析 canonical） */
        $aliasMap = [];
        foreach ($pdo->query("SELECT alias, canonical FROM entity_alias WHERE decided_by<>'待裁决'") as $r) { $aliasMap[(string) $r['alias']] = (string) $r['canonical']; }
        $canon = fn(string $e): string => $aliasMap[$e] ?? $e;
        foreach ($pdo->query("SELECT id, from_entity, to_entity FROM meta_relation") as $r) {
            if (!isset($objectSet[$canon($r['from_entity'])]) || !isset($objectSet[$canon($r['to_entity'])])) {
                $issues['dangling_relation'][] = ['id' => (int) $r['id'], 'from' => $r['from_entity'], 'to' => $r['to_entity']];
            }
        }

        /* ③ 未实现动作 */
        $flows = [];
        foreach ($pdo->query("SELECT id FROM flow_defs") as $r) { $flows[(int) $r['id']] = true; }
        $agents = [];
        require_once __DIR__ . '/AgentCatalogService.php';
        foreach ($pdo->query("SELECT code FROM agent_defs WHERE " . AgentCatalogService::runnableSql()) as $r) { $agents[(string) $r['code']] = true; }
        foreach ($pdo->query("SELECT id, entity, action_code, impl_type, impl_ref FROM meta_action WHERE enabled=1") as $r) {
            $bad = '';
            switch ($r['impl_type']) {
                case 'flow': if (!isset($flows[(int) $r['impl_ref']])) { $bad = 'flow#' . $r['impl_ref'] . ' 不存在'; } break;
                case 'agent':
                    $code = explode('@', (string) $r['impl_ref'])[0];
                    if (strpos((string) $r['impl_ref'], '@') === false && !isset($agents[$code])) { $bad = 'agent ' . $code . ' 不存在或未启用'; }
                    break;
                case 'api': if (trim((string) $r['impl_ref']) === '') { $bad = 'api 路径为空'; } break;
                case 'function': if (!function_exists((string) $r['impl_ref'])) { $bad = '函数 ' . $r['impl_ref'] . ' 不存在'; } break;
                case 'orchestrate': if (trim((string) $r['impl_ref']) === '') { $bad = 'orchestrate 引用为空'; } break;
                default: $bad = '未知实现类型 ' . $r['impl_type'];
            }
            if ($bad !== '') { $issues['unimplemented_action'][] = ['action' => $r['entity'] . '.' . $r['action_code'], 'reason' => $bad]; }
        }

        /* ④ 测试残留关系（source=auto） */
        $auto = (int) $pdo->query("SELECT COUNT(*) FROM meta_relation WHERE source='auto'")->fetchColumn();
        if ($auto > 0) { $issues['stale_auto_relation'][] = ['count' => $auto]; }

        /* ⑤ 待裁决别名 */
        foreach ($pdo->query("SELECT alias, canonical FROM entity_alias WHERE decided_by='待裁决'") as $r) {
            $issues['alias_pending'][] = $r['alias'] . ' → ' . $r['canonical'];
        }

        /* ⑥ 测试实体残留（只告警，不阻断——B.10.4 不为测试数据做工程，但要对账）
              注意：孤儿判定已把测试名实体归到这里，这里只补"有字段但名字是测试"的，避免重复 */
        $seenResidue = array_flip($issues['test_residue']);
        foreach ($pdo->query("SELECT entity,name FROM entity_meta WHERE name LIKE '%探针%' OR name LIKE '%可删%' OR name LIKE '%测试%' OR name LIKE '%验证%' OR entity LIKE '%e2e%'") as $r) {
            if (!isset($seenResidue[$r['entity']])) { $issues['test_residue'][] = $r['entity']; }
        }

        $counts = [
            'entities' => count($objectSet), 'fields' => (int) $pdo->query("SELECT COUNT(*) FROM field_meta")->fetchColumn(),
            'relations' => (int) $pdo->query("SELECT COUNT(*) FROM meta_relation")->fetchColumn(),
            'actions' => (int) $pdo->query("SELECT COUNT(*) FROM meta_action")->fetchColumn(),
            'orphan_entity' => count($issues['orphan_entity']), 'dangling_relation' => count($issues['dangling_relation']),
            'unimplemented_action' => count($issues['unimplemented_action']), 'stale_auto_relation' => $auto,
            'alias_pending' => count($issues['alias_pending']), 'test_residue' => count($issues['test_residue']),
            'external_entity' => count($issues['external_entity']),
            'objects' => count($objectSet),
        ];
        /* 结构错误（阻断）= 孤儿/断链/未实现动作/测试残留关系；待裁别名与测试实体只告警不阻断 */
        $structural = $counts['orphan_entity'] + $counts['dangling_relation'] + $counts['unimplemented_action'] + $auto;
        return ['ok' => true, 'pass' => $structural === 0, 'total_issues' => $structural,
            'warnings' => $counts['alias_pending'] + $counts['test_residue'],
            'counts' => $counts, 'issues' => $issues, 'generated_at' => date('Y-m-d H:i:s')];
    }

    /* ───────────── N1 影子模式 ───────────── */
    /** 记一条影子：Agent 的建议 vs 人的实际动作（agreement=1 一致 / 0 不一致） */
    public static function shadowRecord(int $actionId, array $payload, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, entity, action_code FROM meta_action WHERE id=?'); $st->execute([$actionId]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) { return ['ok' => false, 'error' => '动作不存在']; }
        $proposed = trim((string) ($payload['proposed'] ?? ''));
        $human = trim((string) ($payload['human_action'] ?? ''));
        if ($proposed === '' || $human === '') { return ['ok' => false, 'error' => 'proposed 与 human_action 必填']; }
        $agreement = !empty($payload['agreement']) ? 1 : 0;
        $pdo->prepare("INSERT INTO shadow_runs (action_id,entity,payload,proposed,human_action,human_by,agreement,note,created_at) VALUES (?,?,?,?,?,?,?,?,?)")
            ->execute([$actionId, (string) $a['entity'], (string) ($payload['payload'] ?? ''), $proposed, $human, $user, $agreement, (string) ($payload['note'] ?? ''), date('Y-m-d H:i:s')]);
        return ['ok' => true, 'id' => (int) $pdo->lastInsertId()] + self::shadowSummary($actionId);
    }

    /** 影子一致率（放权门禁：样本≥5 且 ≥90% 才 auto_allowed） */
    public static function shadowSummary(int $actionId): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT COUNT(*) n, COALESCE(SUM(agreement),0) ok FROM shadow_runs WHERE action_id=?");
        $st->execute([$actionId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        $n = (int) ($r['n'] ?? 0); $ok = (int) ($r['ok'] ?? 0);
        return ['ok' => true, 'action_id' => $actionId, 'samples' => $n, 'agreed' => $ok,
            'agreement' => $n > 0 ? round($ok / $n * 100, 1) : 0.0,
            'auto_allowed' => ($n >= 5 && ($n > 0 ? $ok / $n : 0) >= 0.9),
            'definition' => '一致率=一致条数/影子条数；样本<5 不判定（未考完证不放权）'];
    }

    /* ───────────── K1 动作 ───────────── */
    public static function actions(string $entity = ''): array
    {
        $pdo = Database::pdo();
        if ($entity !== '') {
            $st = $pdo->prepare("SELECT * FROM meta_action WHERE enabled=1 AND entity=? ORDER BY id");
            $st->execute([$entity]);
        } else {
            $st = $pdo->query("SELECT * FROM meta_action WHERE enabled=1 ORDER BY entity, id");
        }
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 执行动作：agent 真调（留痕）；flow/api/function/orchestrate 返回描述与可执行性（不擅自写业务库） */
    public static function actionRun(int $actionId, array $payload, string $user): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM meta_action WHERE id=? AND enabled=1'); $st->execute([$actionId]);
        $a = $st->fetch(PDO::FETCH_ASSOC);
        if (!$a) { return ['ok' => false, 'error' => '动作不存在或已停用']; }
        /* 🆕 2026-12-03 动作规格（补丁②）：前置条件 / 写回与回滚 / 审计落点 / Agent 授权范围
           一律从 params_json 读（配置化，不改表结构）。缺规格的写动作 fail-closed。 */
        $spec = json_decode((string) ($a['params_json'] ?? '{}'), true);
        $spec = is_array($spec) ? $spec : [];
        $writeback = (int) ($spec['writeback'] ?? 0) === 1;
        $auditRef = trim((string) ($spec['audit_ref'] ?? ''));
        if ($writeback && trim((string) ($spec['rollback_ref'] ?? '')) === '') {
            return ['ok' => false, 'error' => '写回动作未声明 rollback_ref：可执行必须与可审计同步设计，缺回滚依据不予执行'];
        }
        /* 前置条件闸：声明了就必须满足；写动作必须声明（默认拒绝，不许"没写条件就放行"） */
        $pre = $spec['precondition'] ?? null;
        if ($pre === null || $pre === [] || $pre === '') {
            if ($writeback) { return ['ok' => false, 'error' => '写回动作未声明 precondition：拒绝执行（默认拒绝，不猜业务状态）']; }
        } else {
            $pc = self::preconditionCheck($a, $pre, $payload);
            if (!$pc['ok']) { return $pc + ['action' => $a['entity'] . '.' . $a['action_code'], 'gate' => 'precondition']; }
        }
        /* N2 风险分级闸（2026-10-24·战略复盘七）：high 永不可执行；mid 须人工确认；low/zero 可执行 */
        $risk = (string) ($a['risk_level'] ?? 'low');
        if ($risk === 'high') {
            return ['ok' => false, 'risk_level' => $risk, 'error' => '高风险动作：AI 永不可执行（最多给建议）——按生产级风险分级闸拦截'];
        }
        if ($risk === 'mid' && empty($payload['confirm'])) {
            return ['ok' => false, 'risk_level' => $risk, 'need_confirm' => true, 'error' => '中风险动作：须人工点确认（confirm=true）才生效'];
        }
        /* N1 影子门禁：放权前须影子一致率≥90%（样本≥5 才判定；未达标只提示不阻断低风险） */
        $shadow = self::shadowSummary($actionId);
        $shadow_gate = ['samples' => $shadow['samples'], 'agreement' => $shadow['agreement'], 'auto_allowed' => ($shadow['samples'] < 5 || $shadow['agreement'] >= 90)];
        $result = ['ok' => true, 'action' => $a['entity'] . '.' . $a['action_code'], 'impl_type' => $a['impl_type'], 'impl_ref' => $a['impl_ref'],
            'risk_level' => $risk, 'shadow' => $shadow_gate,
            'writeback' => $writeback, 'audit_ref' => ($auditRef !== '' ? $auditRef : 'decision_trace'),
            'rollback_ref' => (string) ($spec['rollback_ref'] ?? '')];
        if ($a['impl_type'] === 'agent') {
            require_once __DIR__ . '/AgentProfileService.php';
            require_once __DIR__ . '/ModelRouter.php';
            $bind = AgentProfileService::parseBind((string) $a['impl_ref']);
            $msg = trim((string) ($payload['message'] ?? ''));
            if ($msg === '') { $msg = '请按你的职责给出简明结论。'; }
            /* 🪪 Agent 独立身份（补丁④）：不再借用员工账号执行。
               员工 = 授权人（issued_by）；执行主体 = agent_code；令牌 TTL 默认 300s，任务结束即回收。 */
            require_once __DIR__ . '/AgentTokenService.php';
            $agentCode = (string) ($bind['code'] ?: (string) $a['impl_ref']);
            $idn = AgentTokenService::issue(
                $agentCode,
                (string) ($payload['task_id'] ?? ('action-' . $actionId . '-' . date('YmdHis'))),
                (array) ($spec['agent_scope'] ?? [$a['entity'] . '.' . $a['action_code']]),
                $user,
                (int) ($spec['token_ttl'] ?? AgentTokenService::TTL_DEFAULT)
            );
            if (empty($idn['ok'])) {
                return ['ok' => false, 'error' => 'Agent 身份令牌签发失败（fail-closed，不降级借用员工身份）：' . (string) ($idn['error'] ?? '')];
            }
            try {
            if ($bind['local']) {
                $code = $bind['code'];
                require_once __DIR__ . '/AgentCatalogService.php';
                $row = $pdo->prepare('SELECT * FROM agent_defs WHERE code=? AND ' . AgentCatalogService::runnableSql()); $row->execute([$code]);
                $ag = $row->fetch(PDO::FETCH_ASSOC);
                if (!$ag) { return ['ok' => false, 'error' => '员工不存在、未启用或已弃用：' . $code . '（弃用请走 Agent 目录状态机恢复）']; }
                $sys = (string) ($ag['prompt'] ?? '');
                $r = ModelRouter::askAny('llm', [['role' => 'system', 'content' => $sys], ['role' => 'user', 'content' => $msg]], ['temperature' => 0.3, 'max_tokens' => 800]);
                if (!$r) { return ['ok' => false, 'error' => 'LLM 不可达']; }
                $result['answer'] = (string) ($r['content'] ?? '');
                $result['agent'] = $code;
            } else {
                /* 跨引擎：走 AgentProfileService（内部 EngineAuth 签名） */
                $rr = AgentProfileService::remoteAgentRun($bind['engine'], $bind['code'], $msg);
                if (!$rr) { return ['ok' => false, 'error' => '跨引擎员工不可达：' . $a['impl_ref']]; }
                $result['answer'] = (string) ($rr['answer'] ?? '');
                $result['agent'] = (string) $a['impl_ref'];
            }
            } finally {
                /* 任务级授权：用完即回收（不留常驻权限） */
                try { AgentTokenService::revoke((int) $idn['token_id'], 'auto:task_end'); } catch (Throwable $e) {}
            }
            $result['agent_identity'] = [
                'agent_code' => $agentCode, 'task_id' => (string) $idn['task_id'],
                'token_id' => (int) $idn['token_id'], 'scope' => (array) ($idn['scope'] ?? []),
                'issued_by' => $user, 'revoked_at_task_end' => true,
            ];
            /* 留痕：轨迹（动作执行也是决策点） */
            try {
                require_once __DIR__ . '/DecisionTraceService.php';
                $tr = DecisionTraceService::record('meta_action', $actionId, [$a['impl_type'] . ':' . $a['impl_ref']],
                    $a['entity'] . '.' . $a['action_code'], '', 'action run', $user, 0, mb_substr((string) ($result['answer'] ?? ''), 0, 300));
                /* K1（2026-10-26）：AI 产出必须带来源事件（derived_from） */
                try {
                    if (!empty($tr['id'])) {
                        $oid = (int) ($payload['entity_id'] ?? 0);
                        $ids = [];
                        if ($oid > 0) {
                            require_once __DIR__ . '/SessionStoryService.php';
                            $ids = SessionStoryService::recentEventIds((string) $a['entity'], $oid, 8);
                        }
                        $pdo->prepare('UPDATE decision_trace SET derived_from=? WHERE id=?')->execute([json_encode($ids), (int) $tr['id']]);
                    }
                } catch (Throwable $e) {}
            } catch (Throwable $e) {}
        } else {
            /* 非 agent 动作：返回描述 + 可执行性检查（不擅自执行，防业务写入） */
            $executable = false; $tip = '';
            if ($a['impl_type'] === 'flow') {
                $executable = (int) $pdo->query("SELECT COUNT(*) FROM flow_defs WHERE id=" . (int) $a['impl_ref'])->fetchColumn() > 0;
                $tip = '流程动作：请在流程中心发起（API 不代发起，防越权）';
            } elseif ($a['impl_type'] === 'api') {
                $executable = strpos((string) $a['impl_ref'], '/') === 0;
                $tip = 'API 动作：按引用路径调用（只读接口）';
            } elseif ($a['impl_type'] === 'orchestrate') {
                $executable = trim((string) $a['impl_ref']) !== '';
                $tip = '编排动作：由调度器/意图推进';
            }
            $result['executable'] = $executable;
            $result['tip'] = $tip;
            try {
                require_once __DIR__ . '/DecisionTraceService.php';
                DecisionTraceService::record('meta_action', $actionId, [$a['impl_type'] . ':' . $a['impl_ref']],
                    $a['entity'] . '.' . $a['action_code'] . ' (descriptor)', '未直接执行（防业务写入）', 'action describe', $user);
            } catch (Throwable $e) {}
        }
        return $result;
    }

    /**
     * 前置条件校验（补丁②）：对 payload.entity_id 指向的真实业务行评估声明式条件。
     * 条件形态（params_json.precondition）：
     *   {"all":[{"field":"status","op":"in","values":["draft"]},
     *           {"field":"name","op":"notempty"},
     *           {"field":"amount","op":"gt","value":"0"}]}
     * 支持 op：eq / ne / in / notin / notempty / gt / lt / gte / lte
     * fail-closed：取不到业务行、或操作符不认识 ⇒ 一律拒绝（不猜）。
     */
    private static function preconditionCheck(array $a, $pre, array $payload): array
    {
        $conds = [];
        if (is_array($pre) && isset($pre['all']) && is_array($pre['all'])) { $conds = $pre['all']; }
        elseif (is_array($pre) && isset($pre[0])) { $conds = $pre; }
        elseif (is_array($pre)) { $conds = [$pre]; }
        if (!$conds) { return ['ok' => true, 'precondition' => 'empty']; }

        $eid = (int) ($payload['entity_id'] ?? 0);
        if ($eid <= 0) {
            return ['ok' => false, 'error' => '前置条件需要 payload.entity_id（未指定被校验的业务对象）'];
        }
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT data_json FROM generic_records WHERE id=? AND entity=?");
        $st->execute([$eid, (string) $a['entity']]);
        $dj = $st->fetchColumn();
        if ($dj === false || $dj === null) {
            return ['ok' => false, 'error' => '前置条件校验失败：业务对象不存在（' . $a['entity'] . '#' . $eid . '）'];
        }
        $row = json_decode((string) $dj, true) ?: [];
        $failed = [];
        foreach ($conds as $c) {
            if (!is_array($c)) { continue; }
            $f = (string) ($c['field'] ?? '');
            $op = strtolower((string) ($c['op'] ?? 'eq'));
            if ($f === '') { continue; }
            $v = $row[$f] ?? null;
            $sv = $v === null ? '' : (is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE));
            $ok = match ($op) {
                'eq'      => $sv === (string) ($c['value'] ?? ''),
                'ne'      => $sv !== (string) ($c['value'] ?? ''),
                'in'      => in_array($sv, array_map('strval', (array) ($c['values'] ?? [])), true),
                'notin'   => !in_array($sv, array_map('strval', (array) ($c['values'] ?? [])), true),
                'notempty'=> trim($sv) !== '',
                'gt'      => is_numeric($sv) && (float) $sv > (float) ($c['value'] ?? 0),
                'lt'      => is_numeric($sv) && (float) $sv < (float) ($c['value'] ?? 0),
                'gte'     => is_numeric($sv) && (float) $sv >= (float) ($c['value'] ?? 0),
                'lte'     => is_numeric($sv) && (float) $sv <= (float) ($c['value'] ?? 0),
                default   => null,
            };
            if ($ok === null) { return ['ok' => false, 'error' => '前置条件操作符不支持：' . $op]; }
            if (!$ok) { $failed[] = $f . ' ' . $op . ' ' . json_encode($c['value'] ?? ($c['values'] ?? null), JSON_UNESCAPED_UNICODE) . '（实际=' . $sv . '）'; }
        }
        if ($failed) { return ['ok' => false, 'error' => '前置条件不满足：' . implode('；', $failed)]; }
        return ['ok' => true, 'precondition' => 'passed', 'checked' => count($conds)];
    }

    /* ───────────── 别名（管理动作·已裁决） ───────────── */
    public static function aliases(): array
    {
        $pdo = Database::pdo();
        return $pdo->query("SELECT alias, canonical, source, decided_by, note FROM entity_alias ORDER BY canonical, alias")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 别名 → canonical（未登记者原样返回） */
    public static function canonical(string $entity): string
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT canonical FROM entity_alias WHERE alias=? AND decided_by<>'待裁决'");
        $st->execute([$entity]);
        $c = $st->fetchColumn();
        return $c !== false && $c !== '' ? (string) $c : $entity;
    }

    /* ───────────── K2 关系 ───────────── */
    public static function relations(string $entity = ''): array
    {
        $pdo = Database::pdo();
        if ($entity !== '') {
            $st = $pdo->prepare("SELECT * FROM meta_relation WHERE from_entity=? OR to_entity=? ORDER BY source DESC, id");
            $st->execute([$entity, $entity]);
        } else {
            $st = $pdo->query("SELECT * FROM meta_relation ORDER BY source DESC, id");
        }
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 沿关系遍历（1~2 跳）：返回对象图（只读） */
    public static function traverse(string $entity, int $depth = 2): array
    {
        $pdo = Database::pdo();
        $seen = [$entity => 0];
        $frontier = [$entity];
        $edges = [];
        for ($d = 1; $d <= max(1, $depth); $d++) {
            $next = [];
            foreach ($frontier as $e) {
                $st = $pdo->prepare("SELECT * FROM meta_relation WHERE from_entity=? OR to_entity=?");
                $st->execute([$e, $e]);
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $edges[$r['id']] = $r;
                    foreach ([$r['from_entity'], $r['to_entity']] as $n) {
                        if (!isset($seen[$n])) { $seen[$n] = $d; $next[] = $n; }
                    }
                }
            }
            $frontier = array_unique($next);
            if (!$frontier) { break; }
        }
        return ['ok' => true, 'root' => $entity, 'nodes' => array_map(fn($e, $d) => ['entity' => $e, 'depth' => $d], array_keys($seen), $seen), 'edges' => array_values($edges)];
    }

    /* ───────────── K4 资产：复用率 / 导出 ───────────── */
    public static function reuse(): array
    {
        $pdo = Database::pdo();
        $out = [];
        foreach ($pdo->query("SELECT entity,name FROM entity_meta ORDER BY entity") as $r) {
            $e = (string) $r['entity'];
            /* 测试/探针实体不计入复用率（口径诚实：只算业务对象） */
            if (preg_match('/探针|可删|测试|验证|e2e|demo|probe/i', $e . ' ' . (string) $r['name'])) { continue; }
            $q = fn(string $sql) => (int) $pdo->query($sql)->fetchColumn();
            $out[$e] = [
                'fields' => $q("SELECT COUNT(*) FROM field_meta WHERE entity=" . $pdo->quote($e)),
                'forms' => $q("SELECT COUNT(*) FROM form_defs WHERE entity=" . $pdo->quote($e)),
                'apps' => $q("SELECT COUNT(*) FROM app_defs WHERE entity=" . $pdo->quote($e)),
                'agents' => $q("SELECT COUNT(*) FROM agent_defs WHERE knowledge_domain=" . $pdo->quote($e)),
                'actions' => $q("SELECT COUNT(*) FROM meta_action WHERE entity=" . $pdo->quote($e)),
                'relations' => $q("SELECT COUNT(*) FROM meta_relation WHERE from_entity=" . $pdo->quote($e) . " OR to_entity=" . $pdo->quote($e)),
            ];
            $out[$e]['score'] = $out[$e]['forms'] + $out[$e]['apps'] + $out[$e]['agents'] + $out[$e]['actions'] + $out[$e]['relations'];
        }
        $used = 0; $total = 0;
        foreach ($out as $e => $m) { $total++; if ($m['score'] > 0) { $used++; } }
        return ['ok' => true, 'entities' => $out, 'reuse_rate' => $total > 0 ? round($used / $total * 100, 1) : 0.0, 'used' => $used, 'total' => $total];
    }

    /** 导出本体包（只读）：实体/字段/字典/关系/动作/别名/指标/**术语** → 文件 + 版本行
     *  🆕 2026-12-10：原包只到 metrics，**缺 terms**（实测确认 metrics 已有）——
     *  术语是语义层另一半（含 SQL 映射与认证状态）。补齐后 format 升 /2，导入兼容 /1。 */
    public static function export(string $user): array
    {
        $pdo = Database::pdo();
        $pkg = [
            'format' => 'ceyuan-onto-package/2',
            'exported_at' => date('Y-m-d H:i:s'),
            'entities' => $pdo->query("SELECT * FROM entity_meta ORDER BY entity")->fetchAll(PDO::FETCH_ASSOC),
            'fields' => $pdo->query("SELECT entity, field, label, ftype, dict_key, required, enabled FROM field_meta ORDER BY entity, sort, id")->fetchAll(PDO::FETCH_ASSOC),
            'dicts' => $pdo->query("SELECT * FROM dict_meta ORDER BY dict_key")->fetchAll(PDO::FETCH_ASSOC),
            'relations' => $pdo->query("SELECT from_entity, to_entity, relation_type, strength, source, note FROM meta_relation ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
            'actions' => $pdo->query("SELECT entity, action_code, action_name, impl_type, impl_ref, permission, enabled FROM meta_action ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
            'aliases' => $pdo->query("SELECT alias, canonical, source, decided_by FROM entity_alias ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
            'metrics' => array_map(fn($r) => json_decode((string) $r['data_json'], true), $pdo->query("SELECT data_json FROM generic_records WHERE entity='metric_defs'")->fetchAll(PDO::FETCH_ASSOC)),
            /* 🆕 术语：定义 + 物理映射 + SQL + 认证状态 + 版本 + 来源权重 */
            'terms' => $pdo->query("SELECT term, term_key, entity, field, definition, owner, source, status, version,
                                           decided_by, sql_text, sql_status, COALESCE(source_rank,0) AS source_rank
                                    FROM term_catalog ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
        ];
        $counts = ['entities' => count($pkg['entities']), 'fields' => count($pkg['fields']), 'dicts' => count($pkg['dicts']),
            'relations' => count($pkg['relations']), 'actions' => count($pkg['actions']), 'aliases' => count($pkg['aliases']),
            'metrics' => count($pkg['metrics']), 'terms' => count($pkg['terms'])];
        $dir = __DIR__ . '/../backup/onto';
        if (!is_dir($dir)) { mkdir($dir, 0777, true); }
        $ver = 'v' . date('Ymd_His');
        $file = $dir . '/onto_' . $ver . '.json';
        file_put_contents($file, json_encode($pkg, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        $pdo->prepare('INSERT INTO onto_version (version,note,counts_json,payload_json,created_by,created_at) VALUES (?,?,?,?,?,?)')
            ->execute([$ver, '本体导出', json_encode($counts, JSON_UNESCAPED_UNICODE), mb_substr(json_encode($pkg, JSON_UNESCAPED_UNICODE), 0, 200000), $user, date('Y-m-d H:i:s')]);
        return ['ok' => true, 'version' => $ver, 'file' => $file, 'counts' => $counts];
    }

    /** 导入预检（dry-run，不写库）：结构校验 + 与现有差异；兼容 /1（无 terms）与 /2 */
    public static function importDryRun(array $pkg): array
    {
        $pdo = Database::pdo();
        $errs = []; $notes = [];
        $fmt = (string) ($pkg['format'] ?? '');
        if (!in_array($fmt, ['ceyuan-onto-package/1', 'ceyuan-onto-package/2'], true)) { $errs[] = '格式标记不匹配（支持 /1 与 /2）'; }
        foreach (['entities', 'fields', 'relations', 'actions'] as $k) { if (!isset($pkg[$k]) || !is_array($pkg[$k])) { $errs[] = "缺少 {$k}"; } }
        if ($fmt === 'ceyuan-onto-package/1') { $notes[] = '旧格式 /1：不含 terms，术语需另行迁移'; }
        if ($fmt === 'ceyuan-onto-package/2' && (!isset($pkg['terms']) || !is_array($pkg['terms']))) { $errs[] = '/2 格式必须含 terms'; }
        if ($errs) { return ['ok' => false, 'errors' => $errs]; }
        $cur = [
            'entities' => (int) $pdo->query('SELECT COUNT(*) FROM entity_meta')->fetchColumn(),
            'fields' => (int) $pdo->query('SELECT COUNT(*) FROM field_meta')->fetchColumn(),
            'relations' => (int) $pdo->query('SELECT COUNT(*) FROM meta_relation')->fetchColumn(),
            'actions' => (int) $pdo->query('SELECT COUNT(*) FROM meta_action')->fetchColumn(),
            'metrics' => (int) $pdo->query("SELECT COUNT(*) FROM generic_records WHERE entity='metric_defs'")->fetchColumn(),
            'terms' => (int) $pdo->query('SELECT COUNT(*) FROM term_catalog')->fetchColumn(),
        ];
        return ['ok' => true, 'dry_run' => true,
            'incoming' => ['entities' => count($pkg['entities']), 'fields' => count($pkg['fields']),
                'relations' => count($pkg['relations']), 'actions' => count($pkg['actions']),
                'metrics' => count((array) ($pkg['metrics'] ?? [])), 'terms' => count((array) ($pkg['terms'] ?? []))],
            'current' => $cur, 'notes' => $notes, 'note' => '仅预检，未写库；合并策略（新增/覆盖/跳过）待裁决'];
    }
}
