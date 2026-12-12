<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🔐 mask-inc.php · 列表/详情页统一脱敏小函数（2026-12-03）
 * ============================================================================
 * 为什么单独一个 inc：策元有 8+ 个中心页各自 `SELECT ... data_json` 后直接渲染，
 *   逐个复制 6 行脱敏块会漂移（复制即漂移）。这里只暴露两个函数，各页一行调用。
 * 用法（同一条链路上所有 decode 之后都要过一遍）：
 *     require_once __DIR__ . '/core/mask-inc.php';
 *     $d = mask_row('cus_master', $d, $user);          // 详情/单行
 *     $rows = mask_rows('insp_master', $rows, $user);  // 批量（元素是 data_json 数组）
 * 铁律：只读投影；异常不得让页面挂，但必须留痕（不能静默降级成明文照出）。
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/FieldMaskService.php';

if (!function_exists('mask_row')) {
    /** 单行投影（$d 为已 decode 的业务数组） */
    function mask_row(string $entity, array $d, ?array $user = null): array
    {
        if ($entity === '' || !$d) { return $d; }
        $u = $user ?: (array) ($_SESSION['portal_user'] ?? []);
        try {
            [$out] = FieldMaskService::projectRow($entity, $d, $u);
            return $out;
        } catch (Throwable $e) {
            try {
                require_once __DIR__ . '/OpLogService.php';
                OpLogService::log('update', 'field_meta', 0, '列表脱敏异常（fail-open）：' . $entity . ' · ' . $e->getMessage(), ['module' => 'mask:inc']);
            } catch (Throwable $e2) {}
            return $d;
        }
    }
}

if (!function_exists('mask_rows')) {
    /** 批量投影（$rows 每行的 data_json 会被就地替换为遮蔽后的 JSON，供后续 decode） */
    function mask_rows(string $entity, array $rows, ?array $user = null): array
    {
        if ($entity === '' || !$rows) { return $rows; }
        $u = $user ?: (array) ($_SESSION['portal_user'] ?? []);
        try {
            foreach ($rows as $i => $r) {
                if (!is_array($r) || !array_key_exists('data_json', $r)) { continue; }
                $d = json_decode((string) $r['data_json'], true);
                if (!is_array($d)) { continue; }
                [$m, $touched] = FieldMaskService::projectRow($entity, $d, $u);
                if ($touched) { $rows[$i]['data_json'] = json_encode($m, JSON_UNESCAPED_UNICODE); }
            }
            return $rows;
        } catch (Throwable $e) {
            try {
                require_once __DIR__ . '/OpLogService.php';
                OpLogService::log('update', 'field_meta', 0, '批量脱敏异常（fail-open）：' . $entity . ' · ' . $e->getMessage(), ['module' => 'mask:inc']);
            } catch (Throwable $e2) {}
            return $rows;
        }
    }
}
