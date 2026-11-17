<?php
/* ═══════════════════════════════════════════════════════════
 * 🪪 OboService · 以人身份执行（K0 · PI 评审第一优先）
 * 2026-10-26 · 基如山位
 * 问题：ai_gateway 共享 X-AI-Key，AI 动作审计追不到具体人（operation_log 里 admin/空）。
 * 方案：AI 调用携带 X-Act-As（发起人）+ X-Act-Ts + X-Act-Sig（HMAC）；
 *       对侧验签后才认；留痕写 actor_kind=ai_act_as 与真实用户。
 * 铁律：客户端不可伪造（签名用引擎密钥，仅服务端持有）；超 5 分钟拒绝。
 * ═══════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Config.php';
require_once __DIR__ . '/EngineAuth.php';

class OboService
{
    private static function secret(): string
    {
        $cfg = require __DIR__ . '/../config/engines.php';
        return (string) ($cfg['secret'] ?? '');
    }

    public static function sign(string $actor, int $ts = 0): array
    {
        $ts = $ts ?: time();
        $sig = hash_hmac('sha256', $ts . '|' . $actor, self::secret());
        return ['X-Act-As' => $actor, 'X-Act-Ts' => (string) $ts, 'X-Act-Sig' => $sig];
    }

    /** 验签：返回 actor 或 null（含过期/伪造） */
    public static function verify(?string $actor, ?string $ts, ?string $sig, int $skew = 300): ?string
    {
        $actor = trim((string) $actor);
        if ($actor === '' || !preg_match('/^[\w@.:-]{1,64}$/u', $actor)) { return null; }
        $t = (int) $ts;
        if ($t <= 0 || abs(time() - $t) > $skew) { return null; }
        $expect = hash_hmac('sha256', $t . '|' . $actor, self::secret());
        return hash_equals($expect, (string) $sig) ? $actor : null;
    }

    /** 从 $_SERVER 取 OBO 头（php-cgi 无 getallheaders） */
    public static function fromServer(): ?string
    {
        $actor = $_SERVER['HTTP_X_ACT_AS'] ?? '';
        $ts = $_SERVER['HTTP_X_ACT_TS'] ?? '';
        $sig = $_SERVER['HTTP_X_ACT_SIG'] ?? '';
        return self::verify($actor, $ts, $sig);
    }

    public static function current(): string
    {
        $u = currentUser();
        if ($u) { return (string) ($u['username'] ?? 'unknown'); }
        return 'system:ai';
    }
}
