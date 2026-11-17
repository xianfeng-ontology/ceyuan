<?php
/* ============================================================
 * RiskGuard · 风控引擎（S4：设备指纹 / IP 信誉 / 蜜罐 / 异常模式）
 * ------------------------------------------------------------
 * 能力：
 *  1. 蜜罐：登录表单注入随机隐藏字段，机器人自动填值 → 识别
 *  2. 设备指纹：前端采集（UA/语言/时区/屏幕/canvas hash）→ 服务端归一化 hash
 *     → login_devices 台账（新设备识别、信任标记）
 *  3. IP 信誉：ip_reputation（失败计数/评分/封禁）——封禁 IP 直接拒登
 *  4. 综合判定 assess：风险分级 low/medium/high → 动作（放行/验证码/拒绝/告警）
 * 铁律：风控只加门槛不松门槛；判定结果审计留痕（reason=risk_*）
 * ============================================================ */
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class RiskGuard`（平台级治本）。 */
if (class_exists('RiskGuard', false)) { return; }

final class RiskGuard
{
    /* ================= 蜜罐 ================= */

    /** 生成蜜罐字段名（存 session），返回字段名供表单渲染 */
    public static function honeypotField(): string
    {
        $name = 'hp_' . bin2hex(random_bytes(4));
        $_SESSION['honeypot'] = $name;
        return $name;
    }

    /** 蜜罐校验：该字段应为空（真人浏览器不填隐藏字段，机器人会填） */
    public static function honeypotOk(array $post): bool
    {
        $name = (string) ($_SESSION['honeypot'] ?? '');
        unset($_SESSION['honeypot']); // 一次性
        if ($name === '') { return true; } // 未启用蜜罐（老页面）放行
        return trim((string) ($post[$name] ?? '')) === '';
    }

    /* ================= 设备指纹 ================= */

    /** 服务端归一化设备指纹（前端采集串 → 稳定 hash） */
    public static function deviceHash(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') { return ''; }
        return substr(hash('sha256', $raw), 0, 32);
    }

    /** 记录设备（登录成功时）；返回 [isNew, trusted] */
    public static function registerDevice(int $userId, string $fp, string $ip, string $ua): array
    {
        $h = self::deviceHash($fp);
        if ($h === '') { return [false, false]; }
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, trusted FROM login_devices WHERE user_id=? AND device_hash=?');
        $st->execute([$userId, $h]);
        $row = $st->fetch();
        $now = date('Y-m-d H:i:s');
        if ($row) {
            $pdo->prepare('UPDATE login_devices SET last_seen=?, last_ip=?, ua=? WHERE id=?')
                ->execute([$now, $ip, mb_substr($ua, 0, 200), (int) $row['id']]);
            return [false, (int) ($row['trusted'] ?? 0) === 1];
        }
        $pdo->prepare('INSERT INTO login_devices (user_id, device_hash, ua, last_ip, first_seen, last_seen, trusted) VALUES (?,?,?,?,?,?,0)')
            ->execute([$userId, $h, mb_substr($ua, 0, 200), $ip, $now, $now]);
        return [true, false]; // 新设备、未信任
    }

    /* ================= IP 信誉 ================= */

    /** IP 是否被封禁 */
    public static function ipBlocked(string $ip): bool
    {
        if ($ip === '' || $ip === '127.0.0.1') { return false; } // 回环不封（本地开发）
        $st = Database::pdo()->prepare('SELECT blocked FROM ip_reputation WHERE ip=?');
        $st->execute([$ip]);
        return (int) $st->fetchColumn() === 1;
    }

    /** IP 失败计数（1 小时窗口）+ 评分更新 */
    public static function ipScore(string $ip): int
    {
        if ($ip === '') { return 0; }
        $pdo = Database::pdo();
        /* 🔧 2026-11-11 验证码死循环修复：口径与 LoginGuard::failCount 对齐，
           只统计「凭据类失败」。原实现把 bad_captcha / bad_nonce / locked / rate_limited
           全算进去 ⇒ 一次验证码没输对 → ipScore +10 → 强制验证码 → 更多 bad_captcha
           → 6 次后 ipScore>=60 直接 deny，用户被自己产生的误报锁死。 */
        $st = $pdo->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip=? AND success=0 AND reason IN ("bad_credentials","no_such_user","bad_totp") AND created_at >= datetime("now","localtime","-60 minutes")');
        $st->execute([$ip]);
        $fails = (int) $st->fetchColumn();
        // 评分：失败数映射 0-100（>20 次封顶）
        $score = min(100, $fails * 10);
        $pdo->prepare('INSERT INTO ip_reputation (ip, score, fail_count, updated_at) VALUES (?,?,?,datetime("now","localtime"))
            ON CONFLICT(ip) DO UPDATE SET score=?, fail_count=?, updated_at=datetime("now","localtime")')
            ->execute([$ip, $score, $fails, $score, $fails]);
        return $score;
    }

    /** 人工封禁/解封 IP */
    public static function setIpBlocked(string $ip, bool $blocked, string $note = ''): void
    {
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO ip_reputation (ip, blocked, note, updated_at) VALUES (?,?,?,datetime("now","localtime"))
            ON CONFLICT(ip) DO UPDATE SET blocked=?, note=?, updated_at=datetime("now","localtime")')
            ->execute([$ip, $blocked ? 1 : 0, $note, $blocked ? 1 : 0, $note]);
    }

    /* ================= 综合判定 ================= */

    /**
     * 风险综合判定（登录 POST 时调用）
     * 返回 [level, reasons, actions]：level low/medium/high
     * actions: verify_captcha（要求验证码）/ deny（拒绝）/ allow
     */
    public static function assess(string $username, string $ip, string $fp, string $ua, array $post): array
    {
        $reasons = [];
        // ① 蜜罐命中 = 机器人（最高风险）
        if (!self::honeypotOk($post)) {
            return ['level' => 'high', 'reasons' => ['honeypot_hit'], 'actions' => ['deny']];
        }
        // ② IP 封禁
        if (self::ipBlocked($ip)) {
            return ['level' => 'high', 'reasons' => ['ip_blocked'], 'actions' => ['deny']];
        }
        // ③ IP 信誉（失败多 → 高危）
        $score = self::ipScore($ip);
        if ($score >= 60) { $reasons[] = 'ip_score_' . $score; }
        // ④ 无指纹（脚本化请求，无 JS 环境）→ 中危（真浏览器必带；CLI 测试工具需显式提供）
        if ($fp === '') { $reasons[] = 'no_device_fp'; }
        // ⑤ UA 完全缺失（连 UA 都不带的请求是纯脚本特征；curl 等工具有 UA 不算）
        if (trim($ua) === '') { $reasons[] = 'suspicious_ua'; }

        if (in_array('ip_score', array_map(fn($r) => explode('_', $r)[0], $reasons), true) && $score >= 60) {
            return ['level' => 'high', 'reasons' => $reasons, 'actions' => ['deny']];
        }
        if ($reasons !== []) {
            return ['level' => 'medium', 'reasons' => $reasons, 'actions' => ['verify_captcha']];
        }
        return ['level' => 'low', 'reasons' => [], 'actions' => ['allow']];
    }
}
