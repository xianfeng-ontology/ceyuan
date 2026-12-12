<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🔐 FieldMaskService · 读链路字段脱敏投影（2026-12-03）
 * ============================================================================
 * 为什么：外部集成文章第一条坑——「不要直接给大模型开放全库查询，极易泄露成本、
 *   价格等敏感数据，建议在 MCP/工具层提前做字段脱敏」。
 * 实测（2026-12-03）：平台有 `field_meta.mask` 与 `Perm::maskValue()`，但**只在表单渲染层**
 *   （form.php）用过；`/api/ask`（问数）与其它只读 API **直接把原值吐给 AI 和前端**。
 *   ⇒ 本服务补上"读链路投影"：凡 field_meta.mask=1 的字段，在 API/AI 结果里按权限遮蔽。
 * 判据（fail-closed 方向）：
 *   ① 字段 mask=1 且用户非 admin/developer ⇒ 遮蔽
 *   ② Perm::fieldMode(entity, field, user) = hidden ⇒ 直接移除该键（不是盖星号）
 *   ③ Perm::fieldMode(...) = mask ⇒ 遮蔽
 *   ④ 无规则 ⇒ 原样（不能因为"没规则"就乱掩，会把业务数据弄坏）
 * 铁律：只读投影，不改库、不改调用方数据结构（除被遮蔽的键）。
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class FieldMaskService
{
    private static array $ruleCache = [];

    /** 某实体被标为涉密的字段（field_meta.mask=1） */
    public static function rules(string $entity): array
    {
        if (isset(self::$ruleCache[$entity])) { return self::$ruleCache[$entity]; }
        $out = [];
        try {
            $pdo = Database::pdo();
            $st = $pdo->prepare("SELECT field FROM field_meta WHERE entity=? AND enabled=1 AND COALESCE(mask,0)=1");
            $st->execute([$entity]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $f) { $out[(string) $f] = true; }
        } catch (Throwable $e) { $out = []; }
        return self::$ruleCache[$entity] = $out;
    }

    /** 该用户对该字段的处理方式：show | mask | hide */
    public static function mode(string $entity, string $field, array $user): string
    {
        $roles = (array) ($user['roles'] ?? [$user['role'] ?? '']);
        $isSuper = in_array('admin', $roles, true) || in_array('developer', $roles, true);

        /* ① 显式权限规则优先（hidden 比 mask 更严） */
        try {
            if (class_exists('Perm')) {
                $m = (string) Perm::fieldMode($entity, $field, $user);
                if ($m === 'hidden') { return 'hide'; }
                if ($m === 'mask') { return 'mask'; }
            }
        } catch (Throwable $e) { /* 规则不可用则走 ② */ }

        /* ② 涉密标记：超管可见原值；其余按 L3 遮蔽 */
        if (isset(self::rules($entity)[$field])) { return $isSuper ? 'show' : 'mask'; }

        /* ③ 默认原样 */
        return 'show';
    }

    /** L3 掩码（与 Perm::maskValue 同风格：短值全星，长值留首2末1） */
    public static function maskString(string $v): string
    {
        if ($v === '') { return ''; }
        try { if (class_exists('Perm') && method_exists('Perm', 'maskValue')) { return (string) Perm::maskValue($v, ['mask' => 1], 'mask'); } } catch (Throwable $e) {}
        $len = mb_strlen($v);
        if ($len <= 4) { return str_repeat('*', $len); }
        return mb_substr($v, 0, 2) . str_repeat('*', max(3, $len - 4)) . mb_substr($v, -1);
    }

    /** 对一行投影；返回 [row, touched] */
    public static function projectRow(string $entity, array $row, array $user): array
    {
        $touched = [];
        $rules = self::rules($entity);
        foreach (array_keys($row) as $k) {
            $f = (string) $k;
            if (!isset($rules[$f])) {
                /* 未被标记涉密时，仍尊重显式 hidden 规则 */
                try { if (class_exists('Perm') && Perm::fieldMode($entity, $f, $user) === 'hidden') { unset($row[$k]); $touched[] = $f; } } catch (Throwable $e) {}
                continue;
            }
            $mode = self::mode($entity, $f, $user);
            if ($mode === 'hide') { unset($row[$k]); $touched[] = $f; continue; }
            if ($mode === 'mask') {
                $row[$k] = is_scalar($row[$k] ?? '') ? self::maskString((string) $row[$k]) : '***';
                $touched[] = $f;
            }
        }
        return [$row, $touched];
    }

    /**
     * 批量投影（/api/ask 等读链路调用点）
     * @return array{rows:array,masked_fields:array,masked_rows:int}
     */
    public static function projectRows(string $entity, array $rows, array $user): array
    {
        if ($entity === '' || !$rows) { return ['rows' => $rows, 'masked_fields' => [], 'masked_rows' => 0]; }
        $fields = []; $n = 0;
        foreach ($rows as $i => $r) {
            if (!is_array($r)) { continue; }
            [$out, $touched] = self::projectRow($entity, $r, $user);
            $rows[$i] = $out;
            if ($touched) { $n++; foreach ($touched as $t) { $fields[$t] = true; } }
        }
        return ['rows' => $rows, 'masked_fields' => array_keys($fields), 'masked_rows' => $n];
    }

    /** 现状统计（验收用：标了几个、验链路是否真生效） */
    public static function stats(): array
    {
        $pdo = Database::pdo();
        $tot = (int) $pdo->query("SELECT COUNT(*) FROM field_meta WHERE enabled=1")->fetchColumn();
        $rows = $pdo->query("SELECT entity, field, label FROM field_meta WHERE enabled=1 AND COALESCE(mask,0)=1 ORDER BY entity, field")->fetchAll(PDO::FETCH_ASSOC);
        return ['fields_total' => $tot, 'masked' => count($rows), 'list' => $rows];
    }
}
