<?php
/**
 * AgentMetricService —— 数字员工验收指标服务（G3 · 2026-10-27）
 * ------------------------------------------------------------------
 * 问题：27/27 个 agent_defs 都有 accept_metric 文案，但**全仓无一处代码计算这些值**
 *   ⇒ "可配不可验收"。本服务把每个文案解析成**一条可执行 SQL**并逐员工求值。
 *
 * 口径三原则：
 *   ① **有 SQL 才算可算**（不是"有文案"）；SQL 跑不动 ⇒ unsupported，不许静默置 0；
 *   ② 无数据 ⇒ value=null + confidence=no_data（**不撒谎**，不写成 0 冒充"很差"）；
 *   ③ 阈值来自原文（如 ≥70%）；原文没给阈值 ⇒ confidence=no_threshold。
 *
 * 数据源（全部本库真实表）：agent_experiences / agent_tasks(cards_json 内的 agent_code) / decision_trace
 */
if (class_exists('AgentMetricService', false)) { return; }

class AgentMetricService
{
    /** 六大指标族：code => [名称, 维度, SQL(:agent 占位), 方向, 说明] */
    public static function families(): array
    {
        $taskFilter = "%\"agent_code\":\"" . "' || :agent || '" . "\"%";
        return [
            'AGENT_ADOPT_RATE' => [
                'AI 自检绿灯占比', 'effectiveness',
                "SELECT ROUND(100.0*SUM(CASE WHEN feedback='accepted' THEN 1 ELSE 0 END)/COUNT(*),1) FROM agent_experiences WHERE agent_key LIKE :agent || '%'",
                '>=', 'agent_experiences 中 accepted 占比（AI 自评，非人采纳）',
            ],
            'AGENT_ACCURACY' => [
                '核验准确率', 'quality',
                "SELECT ROUND(100.0*(1.0-SUM(CASE WHEN feedback='rejected' THEN 1 ELSE 0 END)*1.0/COUNT(*)),1) FROM agent_experiences WHERE agent_key LIKE :agent || '%'",
                '>=', 'AI 结论未被人工否决占比（100 减 rejected%）',
            ],
            'AGENT_COVERAGE' => [
                '预审覆盖率', 'coverage',
                "SELECT ROUND(100.0*(SELECT COUNT(*) FROM agent_tasks WHERE cards_json LIKE '$taskFilter')/(SELECT COUNT(*) FROM agent_tasks),1)",
                '>=', '该员工参与任务 / 全部任务',
            ],
            'AGENT_ON_TIME' => [
                '交付准时率', 'timeliness',
                "SELECT ROUND(100.0*SUM(CASE WHEN status='done' AND julianday(COALESCE(finished_at,created_at))-julianday(created_at)<=1 THEN 1 ELSE 0 END)/NULLIF(SUM(CASE WHEN status='done' THEN 1 ELSE 0 END),0),1) FROM agent_tasks WHERE cards_json LIKE '$taskFilter'",
                '>=', '完成且 24h 内完成 / 已完成',
            ],
            'AGENT_ERROR_RATE' => [
                '差错率', 'reliability',
                "SELECT ROUND(100.0*SUM(CASE WHEN status='exception' THEN 1 ELSE 0 END)/COUNT(*),1) FROM agent_tasks WHERE cards_json LIKE '$taskFilter'",
                '<=', '异常任务 / 全部任务（越低越好）',
            ],
            'AGENT_HANDOFF_RATE' => [
                '交付达标率', 'delivery',
                "SELECT ROUND(100.0*SUM(CASE WHEN status='done' THEN 1 ELSE 0 END)/NULLIF(SUM(CASE WHEN status IN('done','paused') THEN 1 ELSE 0 END),0),1) FROM agent_tasks WHERE cards_json LIKE '$taskFilter'",
                '>=', 'done/(done+paused)，代理「交付达标」',
            ],
        ];
    }

    /** 文案 → 指标族（纯规则，可审计；解析不出的返回 null，不猜） */
    public static function resolveFamily(string $acceptMetric): ?array
    {
        $t = trim($acceptMetric);
        $thr = null;
        if (preg_match('/(≥|>=|不低于)\s*([0-9.]+)\s*%?/u', $t, $m)) $thr = (float)$m[2];
        elseif (preg_match('/(≤|<=|不高于|不超过)\s*([0-9.]+)\s*%?/u', $t, $m)) $thr = (float)$m[2];
        elseif (preg_match('/([0-9.]+)\s*%\s*(以下|以内)/u', $t, $m)) $thr = (float)$m[1];
        elseif (preg_match('/100\s*%/', $t)) $thr = 100.0;

        if (mb_strpos($t, '采纳率') !== false) return ['AGENT_ADOPT_RATE', $thr];
        if (mb_strpos($t, '准确率') !== false) return ['AGENT_ACCURACY', $thr];
        if (mb_strpos($t, '覆盖率') !== false) return ['AGENT_COVERAGE', $thr];
        if (mb_strpos($t, '准时率') !== false) return ['AGENT_ON_TIME', $thr];
        if (mb_strpos($t, '差错率') !== false) return ['AGENT_ERROR_RATE', $thr];
        if (mb_strpos($t, '交付达标') !== false || mb_strpos($t, '周转') !== false) return ['AGENT_HANDOFF_RATE', $thr];
        return null;
    }

    /** 单员工求值 */
    public static function evaluate(PDO $db, string $agentCode, string $family, ?float $threshold): array
    {
        $F = self::families()[$family] ?? null;
        if (!$F) return ['value' => null, 'confidence' => 'unknown_family'];
        [$name, $dim, $sql, $dir, $note] = $F;
        try {
            $st = $db->prepare($sql);
            $st->execute([':agent' => $agentCode]);
            $v = $st->fetchColumn();
            if ($v === null || $v === false) return ['value' => null, 'confidence' => 'no_data', 'metric' => $name, 'dimension' => $dim];
            $v = (float)$v;
            $passed = null;
            if ($threshold !== null) $passed = ($dir === '>=') ? ($v >= $threshold) : ($v <= $threshold);
            return ['value' => $v, 'threshold' => $threshold, 'direction' => $dir, 'passed' => $passed,
                    'confidence' => $threshold === null ? 'no_threshold' : 'ok',
                    'metric' => $name, 'dimension' => $dim, 'note' => $note];
        } catch (Throwable $e) {
            return ['value' => null, 'confidence' => 'sql_error', 'error' => mb_substr($e->getMessage(), 0, 120)];
        }
    }

    /** 全量：读 agent_defs，逐条解析 + 求值 */
    public static function runAll(PDO $db): array
    {
        $rows = $db->query("SELECT code,name,domain,accept_metric,enabled FROM agent_defs ORDER BY id")->fetchAll();
        $out = ['total' => count($rows), 'computable' => 0, 'with_data' => 0, 'unsupported' => [], 'items' => []];
        foreach ($rows as $r) {
            $res = self::resolveFamily((string)$r['accept_metric']);
            if ($res === null) {
                $out['unsupported'][] = ['code' => $r['code'], 'accept_metric' => $r['accept_metric'], 'reason' => '文案无法解析为指标族'];
                $out['items'][] = ['code' => $r['code'], 'name' => $r['name'], 'family' => null, 'value' => null, 'confidence' => 'unparsed'];
                continue;
            }
            [$fam, $thr] = $res;
            $ev = self::evaluate($db, (string)$r['code'], $fam, $thr);
            if ($ev['confidence'] !== 'sql_error') $out['computable']++;
            if (($ev['value'] ?? null) !== null) $out['with_data']++;
            if ($ev['confidence'] === 'sql_error') $out['unsupported'][] = ['code' => $r['code'], 'reason' => 'SQL 执行失败', 'error' => $ev['error'] ?? ''];
            $out['items'][] = array_merge(['code' => $r['code'], 'name' => $r['name'], 'family' => $fam,
                'accept_metric' => $r['accept_metric'], 'domain' => $r['domain']], $ev);
        }
        $out['coverage_pct'] = $out['total'] > 0 ? round($out['computable'] * 100 / $out['total'], 1) : 0.0;
        $out['with_data_pct'] = $out['total'] > 0 ? round($out['with_data'] * 100 / $out['total'], 1) : 0.0;
        return $out;
    }
}
