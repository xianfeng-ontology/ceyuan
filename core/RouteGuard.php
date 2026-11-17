<?php
/**
 * RouteGuard —— 执行台写接口的角色闸（T08 · 2026-10-27）
 * ------------------------------------------------------------------
 * 问题（评审 B6）：策元 8 个执行台路由（matdoc/so/delivery/count/mrp/pr/unit/frm）
 *   **只判"登录没登录"，不判"是谁"** ⇒ 任何登录用户（含 viewer 访客）都能开单/过账/发运。
 *
 * 本类口径（三条，防"改 A 崩 B"）：
 *   ① **只管写（POST）**，读接口一律不动 —— 避免把看板/列表打红；
 *   ② **admin 永远放行** —— 防把自己锁在门外（P0 级护栏）；
 *   ③ 角色**允许列表**从调用方传入（单一事实源在调用点，不在此处写死业务）；
 *      未命中 → 403 + `ok:false, code:DENY`，并写 error_log 留痕。
 *
 * 用法（路由文件顶部，$user 已解析之后）：
 *   if (($method ?? 'GET') === 'POST') {
 *       require_once __DIR__ . '/../core/RouteGuard.php';
 *       RouteGuard::requireAny($user, ['warehouse','mm_admin'], '物料异动过账');
 *   }
 */
if (class_exists('RouteGuard', false)) { return; }

class RouteGuard
{
    /** 取用户角色数组（兼容 string / array / roles 列表） */
    public static function rolesOf($user): array
    {
        if (is_string($user) && $user !== '') return [$user];
        if (!is_array($user)) return [];
        if (!empty($user['roles'])) {
            return is_array($user['roles']) ? array_values($user['roles']) : array_map('trim', explode(',', (string) $user['roles']));
        }
        if (!empty($user['role'])) return [(string) $user['role']];
        return [];
    }

    /** 纯判定（可单测，不 exit） */
    public static function allowed($user, array $allowedRoles): bool
    {
        $mine = self::rolesOf($user);
        if (in_array('admin', $mine, true)) return true;          // ① 超管放行
        if (!$mine) return false;
        return (bool) array_intersect($mine, $allowedRoles);
    }

    /** 强制：未登录 401 / 无角色 403（json 输出后 exit） */
    public static function requireAny($user, array $allowedRoles, string $what = '写操作'): void
    {
        if (!$user) {
            http_response_code(401);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (self::allowed($user, $allowedRoles)) return;
        $mine = implode(',', self::rolesOf($user));
        error_log('[RouteGuard] DENY what=' . $what . ' user_roles=' . $mine . ' allowed=' . implode(',', $allowedRoles));
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => ['code' => 'DENY', 'message' => '无权限执行：' . $what, 'need_roles' => $allowedRoles],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
