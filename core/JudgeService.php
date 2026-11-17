<?php
/* ═══════════════════════════════════════════════════════════
 * 🧭 JudgeService · 判断类问题"先发散后收敛"（纠偏D · 战略复盘二）
 * 2026-10-23 · 基如山位
 * 为什么：温度 0.2 + 严格 JSON 的既有提示词天然收敛，只会给"均值方案"；
 *         判断类任务（风险定级/新品/策略）必须先铺开 3~5 个方向（含反共识）再收敛。
 * 铁律：只出草案（A1 契约：JSON 锚定 + 解析失败降级）；不落库；由调用方决定是否采纳。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';

class JudgeService
{
    /** @return array{ok:bool, hypotheses?:array, chosen?:string, why?:string, confidence?:string, weakest_link?:string, raw?:string, error?:string} */
    public static function diverge(string $question, string $context = '', int $maxHyp = 5): array
    {
        require_once __DIR__ . '/PromptService.php';
        require_once __DIR__ . '/ModelRouter.php';
        $pdo = Database::pdo();
        $sys = PromptService::get($pdo, 'judge_diverge', PromptService::default('judge_diverge'));
        $user = "【判断问题】\n" . $question;
        if ($context !== '') { $user .= "\n\n【企业上下文/约束】\n" . $context; }
        $ans = null;
        for ($i = 0; $i < 2; $i++) {   /* LLM 偶发不可达：重试一次（A2 语义；askAny 自带池内 fallback） */
            try {
                $r = ModelRouter::askAny('llm', [
                    ['role' => 'system', 'content' => $sys],
                    ['role' => 'user', 'content' => $user],
                ], ['temperature' => 0.85, 'max_tokens' => 1600]);   /* 温度调高：发散段需要多样性 */
                if (is_array($r) && isset($r['content'])) { $ans = (string) $r['content']; break; }
            } catch (Throwable $e) { $ans = null; }
            usleep(600000);
        }
        if ($ans === null) { return ['ok' => false, 'error' => 'LLM 不可达（已重试一次）']; }
        $j = null;
        if (preg_match('/\{[\s\S]*\}/', (string) $ans, $m)) { $j = json_decode($m[0], true); }
        if (!is_array($j) || empty($j['hypotheses']) || !is_array($j['hypotheses'])) {
            return ['ok' => false, 'error' => 'AI 输出解析失败', 'raw' => mb_substr((string) $ans, 0, 200)];
        }
        $hyp = array_slice($j['hypotheses'], 0, max(3, $maxHyp));
        return [
            'ok' => true,
            'hypotheses' => $hyp,
            'chosen' => (string) ($j['chosen'] ?? ''),
            'why' => (string) ($j['why'] ?? ''),
            'confidence' => (string) ($j['confidence'] ?? ''),
            'weakest_link' => (string) ($j['weakest_link'] ?? ''),
        ];
    }
}
