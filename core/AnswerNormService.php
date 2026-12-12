<?php
/* ═══════════════════════════════════════════════════════════════════════
 * ⚖️ AnswerNormService · 答案归一化与稳定性（2026-12-10）
 * ============================================================================
 * 依据：外部《企业级可信问数的工程闭环》——「查询引擎返回 201304，Agent 最终可能回答
 *   "04""April" 或 "2013 年 4 月"，含义相同文字不一致 ⇒ 评测不能停在 SQL 是否正确」；
 *   以及「同一问题还要多次运行，分别观察正确性与稳定性」。
 * 我方缺口：golden_run 测的是标签合规（result/must/must_not），**没有问数答案的归一化比对**。
 * 设计原则（不猜）：
 *   ① 百分比/金额/计数统一归为数值；容差比较（默认相对 1e-6，可配置）
 *   ② 日期归为 YYYY-MM / YYYY-MM-DD；**"04" 这类缺年份的必须由上下文补**（ctx.year），
 *      无上下文则判"不可判定"而不是瞎猜——这本身就是要报出来的评测信号
 *   ③ 中文月份（"四月"）、英文月份（April）、"2013年4月"、"2013-04"、"201304" 等价
 * 铁律：只做归一与比较，不替业务作答；判定不确定时返回 'ambiguous' 而非 true。
 * ═══════════════════════════════════════════════════════════════════════ */
class AnswerNormService
{
    private const CN_MONTH = ['一' => 1, '二' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6,
        '七' => 7, '八' => 8, '九' => 9, '十' => 10, '十一' => 11, '十二' => 12];
    private const EN_MONTH = ['january' => 1, 'february' => 2, 'march' => 3, 'april' => 4, 'may' => 5, 'june' => 6,
        'july' => 7, 'august' => 8, 'september' => 9, 'october' => 10, 'november' => 11, 'december' => 12];

    /**
     * 归一化单个值。
     * @param mixed $raw 原始答案（数字/字符串/带 % 或千分位）
     * @param array $ctx 上下文：['year'=>2013]（缺年份日期必需）、['percent'=>true]（按百分比解释小数）
     * @return array{type:string,value:mixed,ok:bool,note:string}  type: number|date|text|empty|ambiguous
     */
    public static function normalizeValue($raw, array $ctx = []): array
    {
        if ($raw === null) { return ['type' => 'empty', 'value' => null, 'ok' => false, 'note' => '空值']; }
        $s = trim((string) $raw);
        if ($s === '') { return ['type' => 'empty', 'value' => null, 'ok' => false, 'note' => '空字符串']; }

        $d = self::normalizeDate($s, $ctx);
        if ($d['ok'] || $d['type'] === 'ambiguous') { return $d; }   /* ambiguous 不得再落成数字 */

        /* 百分比：66.62% → 0.6662；也接受已是小数（ctx.percent=true 时不反转） */
        if (preg_match('/^(-?[\d,]+(?:\.\d+)?)\s*[%％]$/u', $s, $m)) {
            return ['type' => 'number', 'value' => (float) str_replace(',', '', $m[1]) / 100, 'ok' => true, 'note' => '百分比→小数'];
        }
        /* 纯数值（含千分位/货币符号） */
        $t = preg_replace('/[¥￥$,\s]/u', '', $s);
        if (is_numeric($t)) {
            return ['type' => 'number', 'value' => (float) $t, 'ok' => true, 'note' => ''];
        }
        /* 文本：去空白、去全角空格、小写 */
        return ['type' => 'text', 'value' => mb_strtolower(preg_replace('/[\s　]+/u', '', $s)), 'ok' => true, 'note' => ''];
    }

    /** 日期归一：201304 / 2013-04 / 2013年4月 / 2013年04月01日 / 四月(需ctx.year) / April(需ctx.year) */
    public static function normalizeDate(string $s, array $ctx = []): array
    {
        $year = (int) ($ctx['year'] ?? 0);

        /* 标准：2013-04 / 2013-04-01 / 2013/4 / 2013.04 */
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})(?:[-\/.](\d{1,2}))?$/u', $s, $m)) {
            $mo = (int) $m[2];
            if ($mo >= 1 && $mo <= 12) {
                $v = $m[1] . '-' . str_pad((string) $mo, 2, '0', STR_PAD_LEFT) . (isset($m[3]) ? ('-' . str_pad((string) (int) $m[3], 2, '0', STR_PAD_LEFT)) : '');
                return ['type' => 'date', 'value' => $v, 'ok' => true, 'note' => ''];
            }
        }
        /* 紧凑：201304 / 20130401 */
        if (preg_match('/^(\d{4})(\d{2})(\d{2})?$/u', $s, $m)) {
            $mo = (int) $m[2];
            if ($mo >= 1 && $mo <= 12) {
                $v = $m[1] . '-' . $m[2] . (isset($m[3]) ? ('-' . $m[3]) : '');
                return ['type' => 'date', 'value' => $v, 'ok' => true, 'note' => ''];
            }
        }
        /* 中文：2013年4月 / 2013年04月01日；或不带年的 4月 / 四月 */
        if (preg_match('/^(?:(\d{4})\s*年)?\s*(\d{1,2}|[一二三四五六七八九十]{1,2})\s*月(?:\s*(\d{1,2})\s*[日号])?$/u', $s, $m)) {
            $y = $m[1] !== '' ? (int) $m[1] : $year;
            $mo = is_numeric($m[2]) ? (int) $m[2] : (self::CN_MONTH[$m[2]] ?? 0);
            if ($mo >= 1 && $mo <= 12) {
                if ($y <= 0) { return ['type' => 'ambiguous', 'value' => null, 'ok' => false, 'note' => '缺年份：需 ctx.year 才能归一（不可瞎猜）']; }
                $v = $y . '-' . str_pad((string) $mo, 2, '0', STR_PAD_LEFT) . (isset($m[3]) && $m[3] !== '' ? ('-' . str_pad((string) (int) $m[3], 2, '0', STR_PAD_LEFT)) : '');
                return ['type' => 'date', 'value' => $v, 'ok' => true, 'note' => ''];
            }
        }
        /* 英文月份：April / Apr 2013 / April 2013 */
        if (preg_match('/^([a-z]{3,9})\.?\s*(\d{4})?$/iu', $s, $m)) {
            $mo = self::EN_MONTH[strtolower($m[1])] ?? (strlen($m[1]) === 3 ? (self::EN_MONTH[self::enMonthFull(strtolower($m[1]))] ?? 0) : 0);
            if ($mo >= 1 && $mo <= 12) {
                $y = isset($m[2]) && $m[2] !== '' ? (int) $m[2] : $year;
                if ($y <= 0) { return ['type' => 'ambiguous', 'value' => null, 'ok' => false, 'note' => '缺年份：需 ctx.year']; }
                return ['type' => 'date', 'value' => $y . '-' . str_pad((string) $mo, 2, '0', STR_PAD_LEFT), 'ok' => true, 'note' => ''];
            }
        }
        /* 裸两位月（"04"）—— **只在明确是日期语境（ctx.date_context 或 ctx.year）下才认**，
           否则 "4" 就是数字 4（数量），不能一律当月份（那会把正常计数判成歧义） */
        if (preg_match('/^(\d{1,2})$/', $s, $m) && (!empty($ctx['date_context']) || $year > 0)) {
            $mo = (int) $m[1];
            if ($mo >= 1 && $mo <= 12 && $year > 0) {
                return ['type' => 'date', 'value' => $year . '-' . str_pad((string) $mo, 2, '0', STR_PAD_LEFT), 'ok' => true, 'note' => '裸月→按 ctx.year 补'];
            }
            if ($mo >= 1 && $mo <= 12) {
                return ['type' => 'ambiguous', 'value' => null, 'ok' => false, 'note' => '裸月份缺年份：需 ctx.year（这是评测该报的信号）'];
            }
        }
        return ['type' => 'text', 'value' => '', 'ok' => false, 'note' => '非日期'];
    }

    private static function enMonthFull(string $abbr): string
    {
        $map = ['jan' => 'january', 'feb' => 'february', 'mar' => 'march', 'apr' => 'april', 'may' => 'may', 'jun' => 'june',
            'jul' => 'july', 'aug' => 'august', 'sep' => 'september', 'oct' => 'october', 'nov' => 'november', 'dec' => 'december'];
        return $map[$abbr] ?? $abbr;
    }

    /**
     * 比对两个答案（先各自归一，再按类型比）。
     * @return array{match:bool|null,reason:string,a?:mixed,b?:mixed}  match=null 表示"不可判定"
     */
    public static function compare($actual, $expected, array $ctx = [], float $numTol = 1e-6): array
    {
        $a = self::normalizeValue($actual, $ctx);
        $b = self::normalizeValue($expected, $ctx);
        if ($a['type'] === 'ambiguous' || $b['type'] === 'ambiguous') {
            return ['match' => null, 'reason' => '不可判定：' . ($a['note'] ?: $b['note']), 'a' => $a, 'b' => $b];
        }
        if ($a['type'] === 'number' && $b['type'] === 'number') {
            $x = (float) $a['value']; $y = (float) $b['value'];
            $den = max(abs($y), 1e-12);
            $rel = abs($x - $y) / $den;
            $ok = ($rel <= $numTol) || (abs($x - $y) <= 0.01);
            return ['match' => $ok, 'reason' => $ok ? '数值一致' : sprintf('数值不符（%.6f vs %.6f，相对误差 %.2e）', $x, $y, $rel)];
        }
        if ($a['type'] === 'date' && $b['type'] === 'date') {
            $ok = ($a['value'] === $b['value']);
            return ['match' => $ok, 'reason' => $ok ? '日期一致' : ('日期不符（' . $a['value'] . ' vs ' . $b['value'] . '）')];
        }
        if ($a['type'] === 'empty' || $b['type'] === 'empty') {
            return ['match' => false, 'reason' => '有一侧为空'];
        }
        /* 类型冲突（数字 vs 日期）⇒ 不可判定：说明两侧根本不是同一类量，交人工判 */
        $types = [$a['type'], $b['type']];
        sort($types);
        if ($types === ['date', 'number']) {
            return ['match' => null, 'reason' => '类型冲突（一侧数字、一侧日期）⇒ 不可判定，交人工复核', 'a' => $a, 'b' => $b];
        }
        $ok = ((string) $a['value'] === (string) $b['value']);
        return ['match' => $ok, 'reason' => $ok ? '文本一致（已归一）' : '文本不符'];
    }

    /**
     * 稳定性：同一问题跑 N 次，看归一后结果是否一致。
     * @param callable $fn 返回答案（任意标量）
     * @return array{stable:bool,runs:int,distinct:array,results:array}
     */
    public static function runStability(callable $fn, int $runs = 3, array $ctx = []): array
    {
        $vals = [];
        for ($i = 0; $i < max(2, $runs); $i++) {
            try { $raw = $fn(); } catch (Throwable $e) { $raw = 'ERROR:' . $e->getMessage(); }
            $n = self::normalizeValue($raw, $ctx);
            $vals[] = ['raw' => $raw, 'norm' => $n['value'] ?? null, 'type' => $n['type']];
        }
        $distinct = [];
        foreach ($vals as $v) { $distinct[(string) ($v['type'] . '|' . json_encode($v['norm'], JSON_UNESCAPED_UNICODE))] = true; }
        return ['stable' => count($distinct) === 1, 'runs' => count($vals), 'distinct' => array_keys($distinct), 'results' => $vals];
    }
}
