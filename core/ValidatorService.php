<?php
/* ═══════════════════════════════════════════════════════════
 * ✅ ValidatorService · 双层校验（纠偏F · 战略复盘三）
 * 2026-10-23 · 基如山位
 * 为什么：文章说"校验反馈是闭环的灵魂"；我们只有失败分类，没有"结果对不对"的判定。
 * 两层：①规则层（必有输出/非空/长度/JSON 可解析/必填键）②语义层（可选）：结果是否匹配任务预期（LLM 当裁判，限量 1 次）
 * 铁律：规则层确定性优先；语义层只作辅助，不单独否决（避免 LLM 自裁判）。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class ValidatorService
{
    /** 规则层校验（确定性，可复跑） */
    public static function ruleCheck(array $card, array $result): array
    {
        $issues = [];
        if (empty($result['ok'])) { $issues[] = '执行失败：' . mb_substr((string) ($result['error'] ?? '未知'), 0, 120); }
        $answer = trim((string) ($result['answer'] ?? ''));
        if ($answer === '') { $issues[] = '输出为空'; }
        elseif (mb_strlen($answer) < 2) { $issues[] = '输出过短（<2 字）'; }
        /* 若卡声明 expect 含"JSON"，则要求输出可解析 */
        $expect = (string) ($card['expect'] ?? '');
        if (stripos($expect, 'json') !== false && $answer !== '') {
            $j = null;
            if (preg_match('/\{[\s\S]*\}/', $answer, $m)) { $j = json_decode($m[0], true); }
            if (!is_array($j)) { $issues[] = 'expect 要求 JSON，但输出不可解析'; }
        }
        return ['ok' => !$issues, 'issues' => $issues, 'layer' => 'rule'];
    }

    /** 语义层校验（可选·LLM 裁判，限量 1 次；失败不单独否决，只并入 issues 供重试） */
    public static function semanticCheck(array $card, array $result, int $timeoutHint = 300): array
    {
        $answer = trim((string) ($result['answer'] ?? ''));
        if ($answer === '') { return ['ok' => false, 'issues' => ['输出为空，跳过语义校验'], 'layer' => 'semantic']; }
        require_once __DIR__ . '/ModelRouter.php';
        $task = (string) ($card['task'] ?? '');
        $expect = (string) ($card['expect'] ?? '');
        $sys = '你是严格的结果质检员。判断【输出】是否完成了【任务】与【预期产出】。只输出 JSON：{"match":true|false,"missing":"缺少什么（无则空）"}。不要解释。';
        $user = "【任务】{$task}\n【预期产出】{$expect}\n【输出】" . mb_substr($answer, 0, 2500);
        try {
            $r = ModelRouter::askAny('llm', [
                ['role' => 'system', 'content' => $sys],
                ['role' => 'user', 'content' => $user],
            ], ['temperature' => 0.1, 'max_tokens' => 300]);
            $txt = is_array($r) ? (string) ($r['content'] ?? '') : '';
            $j = null;
            if (preg_match('/\{[\s\S]*\}/', $txt, $m)) { $j = json_decode($m[0], true); }
            if (!is_array($j) || !array_key_exists('match', $j)) {
                return ['ok' => true, 'issues' => [], 'layer' => 'semantic', 'note' => '裁判输出不可解析，视为通过（不单独否决）'];
            }
            return ['ok' => (bool) $j['match'], 'issues' => $j['match'] ? [] : ['语义不符：' . mb_substr((string) ($j['missing'] ?? '未说明'), 0, 120)], 'layer' => 'semantic'];
        } catch (Throwable $e) {
            return ['ok' => true, 'issues' => [], 'layer' => 'semantic', 'note' => '裁判不可达，视为通过（不单独否决）'];
        }
    }

    /** 合并双层：规则层必须过；语义层不通过则并入 issues（触发重试，但不单独判死） */
    public static function validate(array $card, array $result, bool $semantic = false): array
    {
        $rule = self::ruleCheck($card, $result);
        $issues = $rule['issues'];
        if ($semantic && $rule['ok']) {
            $sem = self::semanticCheck($card, $result);
            if (!$sem['ok']) { $issues = array_merge($issues, $sem['issues']); }
        }
        return ['ok' => empty($issues), 'issues' => $issues, 'layer' => $semantic ? 'rule+semantic' : 'rule'];
    }
}
