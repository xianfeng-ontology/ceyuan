<?php
/**
 * InferService.php — P3 AI 属性推理服务（消费 cat_infer_rule + cat_instance）
 * 职责：
 *   1. 按分类取规则（cat_infer_rule，JSON 语义解释）
 *   2. 按实例属性值（cat_instance.field_values）解释执行规则 → 派生结论（加急/预警/约束）
 *   3. 输出推理上下文供 LLM 注入（知识注入：让 AI 对订单认知更丰富）
 * 边界：推理结果只出草案/上下文，永不自动落业务库（对接只读 + 核心范式）
 * 消费方证明（条件C）：推理代码真实读取 cat_infer_rule 并解释执行
 */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class InferService`（平台级治本）。 */
if (class_exists('InferService', false)) { return; }

class InferService
{
    /** 按分类取启用规则（真实读取 cat_infer_rule） */
    public static function rulesFor(PDO $pdo, string $categoryCode): array
    {
        $st = $pdo->prepare("SELECT * FROM cat_infer_rule WHERE category_code=? AND enabled=1 ORDER BY severity DESC, id");
        $st->execute([$categoryCode]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 解释执行规则：attrs = 实例属性（field=>value），返回派生结论列表 */
    public static function infer(PDO $pdo, string $categoryCode, array $attrs): array
    {
        $conclusions = [];
        foreach (self::rulesFor($pdo, $categoryCode) as $rule) {
            $cond = json_decode($rule['condition_expr'], true);
            $act = json_decode($rule['action_expr'], true);
            if (!is_array($cond) || !is_array($act)) continue;
            $hit = self::evalCond($cond, $attrs);
            if ($hit) {
                $conclusions[] = [
                    'rule' => $rule['rule_name'],
                    'type' => $rule['rule_type'],
                    'severity' => $rule['severity'],
                    'action' => $act,
                ];
            }
        }
        return $conclusions;
    }

    /** JSON 语义条件解释（op: eq/lt/gt/contains；field 取 attrs 值） */
    private static function evalCond(array $cond, array $attrs): bool
    {
        $field = (string) ($cond['field'] ?? '');
        $op = (string) ($cond['op'] ?? 'eq');
        $val = $cond['val'] ?? null;
        $actual = $attrs[$field] ?? null;
        switch ($op) {
            case 'eq': return (string) $actual === (string) $val;
            case 'lt': return is_numeric($actual) && is_numeric($val) && (float) $actual < (float) $val;
            case 'gt': return is_numeric($actual) && is_numeric($val) && (float) $actual > (float) $val;
            case 'contains': return is_string($actual) && strpos($actual, (string) $val) !== false;
        }
        return false;
    }

    /** 生成 LLM 推理上下文（知识注入：规则 + 实例属性） */
    public static function contextFor(PDO $pdo, string $categoryCode, array $attrs = []): string
    {
        $rules = self::rulesFor($pdo, $categoryCode);
        $lines = ["【订单类型 {$categoryCode} 业务规则】"];
        foreach ($rules as $r) {
            $cond = json_decode($r['condition_expr'], true);
            $act = json_decode($r['action_expr'], true);
            $lines[] = "- [{$r['rule_type']}·{$r['severity']}] {$r['rule_name']}: 条件 " .
                ($cond['field'] ?? '?') . ($cond['op'] ?? '') . ($cond['val'] ?? '?') .
                " → 动作 " . json_encode($act, JSON_UNESCAPED_UNICODE);
        }
        if ($attrs) {
            $lines[] = "【当前实例属性】" . json_encode($attrs, JSON_UNESCAPED_UNICODE);
        }
        return implode("\n", $lines);
    }
}
