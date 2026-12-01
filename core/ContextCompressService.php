<?php
/**
 * ContextCompressService · 按问题相关度动态压缩上下文（批次 C · P2-⑨ · 2026-11-30）
 * ------------------------------------------------------------------
 * 替代定长 mb_substr：先按 bigram 重合度 + 本地哈希向量余弦给候选块打分，
 * 再按预算择优整块填充；预算不足时丢弃低分块，只有单块超预算才截断。
 * 铁律：不外发业务文本（embed 走本地哈希闸门）；保留 no_evidence 由调用方负责。
 */
require_once __DIR__ . '/KbService.php';
require_once __DIR__ . '/VectorService.php';

if (class_exists('ContextCompressService', false)) { return; }

final class ContextCompressService
{
    /** 定长切块（供文档摘要等入口复用；与向量索引同口径 500 字） */
    public static function chunks(string $text, int $size = 500): array
    {
        $out = []; $len = mb_strlen($text, 'UTF-8'); $size = max(80, $size);
        for ($i = 0; $i < $len; $i += $size) { $out[] = mb_substr($text, $i, $size, 'UTF-8'); }
        return $out;
    }

    /** 相关度：bigram 重合为主，本地哈希向量余弦为辅（0~1） */
    private static function relevance(string $query, string $text): float
    {
        $q = array_values(array_filter(explode(' ', KbService::bigram($query))));
        $t = array_values(array_filter(explode(' ', KbService::bigram($text))));
        if (!$q || !$t) { return 0.0; }
        $inter = count(array_intersect($q, $t));
        $lex = $inter / sqrt(count($q) * count($t));
        $cos = 0.0;
        try { $cos = max(0.0, VectorService::cosine(VectorService::embed($query), VectorService::embed($text))); }
        catch (Throwable $e) { /* 向量不可用时只用词法分 */ }
        return round(0.75 * $lex + 0.25 * $cos, 6);
    }

    /**
     * 择优填充：返回 ['blocks'=>[['index','text','score','chars']], 'used','budget','omitted','truncated']
     * 保留原始键 index，调用方可回指出处；高分块优先整块保留，不因位于长文后段被截掉。
     */
    public static function fit(array $items, string $query, int $budget = 1600, int $maxItems = 8): array
    {
        $budget = max(120, $budget);
        $maxItems = max(1, $maxItems);
        $scored = [];
        foreach ($items as $k => $v) {
            $text = is_array($v) ? (string) ($v['text'] ?? '') : (string) $v;
            if (trim($text) === '') { continue; }
            $score = self::relevance($query, $text);
            $scored[] = ['index' => $k, 'text' => $text, 'score' => $score, 'chars' => mb_strlen($text, 'UTF-8')];
        }
        usort($scored, static fn($a, $b) => $b['score'] <=> $a['score'] ?: $a['index'] <=> $b['index']);
        $blocks = []; $used = 0; $truncated = false;
        foreach ($scored as $s) {
            if (count($blocks) >= $maxItems) { break; }
            if ($used + $s['chars'] <= $budget) {
                $blocks[] = $s; $used += $s['chars'];
            }
        }
        if (!$blocks && $scored) {
            // 极端情况：单块就超预算 → 截断最高分块，并如实标注
            $top = $scored[0];
            $top['text'] = mb_substr($top['text'], 0, $budget, 'UTF-8');
            $top['chars'] = mb_strlen($top['text'], 'UTF-8');
            $blocks[] = $top; $used = $top['chars']; $truncated = true;
        }
        $included = array_column($blocks, 'index');
        return ['blocks' => $blocks, 'used' => $used, 'budget' => $budget,
            'omitted' => count($scored) - count($blocks), 'truncated' => $truncated,
            'indices' => $included];
    }
}
