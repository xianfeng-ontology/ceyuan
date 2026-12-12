<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🪪 AgentTokenService · Agent 任务级独立身份（补丁④ · 2026-12-03）
 * ============================================================================
 * 为什么：文章《90%的Agent死在Demo》第六节——「Agent 必须有独立身份，不能借用员工
 *   或管理员账号跑任务；任务级动态授权正在成为主流：不持有常驻超级权限，每次任务开始
 *   获得最小必要权限，任务结束后自动回收。」
 * 现状实测（2026-12-03）：策元 OntoService::actionRun 的 Agent 动作用 `$user`（员工会话）
 *   执行 ⇒ 等于"AI 披着员工账号跑"。本服务把身份拆开：
 *       员工 = 授权人（issued_by）；Agent = 执行主体（agent_code）；每次任务一张短期令牌。
 * 铁律：① 令牌明文只在签发时返回一次，库里只存 sha256（泄库不等于泄漏身份）
 *       ② 默认 TTL 300s；任务结束即 revoke（不留常驻权限）
 *       ③ 校验失败一律 fail-closed，不降级成"借用员工身份"
 *       ④ 只写 agent_token 与 op_log，不写业务表
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class AgentTokenService
{
    public const TTL_DEFAULT = 300;
    private static bool $ready = false;

    /** 幂等建表（每进程一次） */
    public static function ensureSchema(): void
    {
        if (self::$ready) { return; }
        $pdo = Database::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS agent_token (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            token_hash TEXT NOT NULL UNIQUE,
            agent_code TEXT NOT NULL,
            task_id    TEXT NOT NULL,
            scope_json TEXT NOT NULL DEFAULT '[]',
            issued_by  TEXT NOT NULL DEFAULT '',
            issued_at  TEXT NOT NULL,
            expires_at TEXT NOT NULL,
            revoked_at TEXT,
            revoked_by TEXT,
            last_used_at TEXT,
            use_count  INTEGER NOT NULL DEFAULT 0
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_agent_token_task ON agent_token(task_id)");
        self::$ready = true;
    }

    /**
     * 签发：返回明文令牌（只此一次）。scope 为最小必要权限清单。
     * @return array{ok:bool,token?:string,token_id?:int,agent_code?:string,task_id?:string,expires_at?:string,error?:string}
     */
    public static function issue(string $agentCode, string $taskId, array $scope, string $issuedBy, int $ttl = self::TTL_DEFAULT): array
    {
        $agentCode = trim($agentCode);
        $taskId = trim($taskId);
        if ($agentCode === '') { return ['ok' => false, 'error' => 'agent_code 必填']; }
        if ($taskId === '') { $taskId = 'adhoc-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)); }
        if (!$scope) { return ['ok' => false, 'error' => 'scope 不能为空（最小必要权限必须显式声明）']; }
        $ttl = max(30, min(3600, $ttl));
        self::ensureSchema();
        $pdo = Database::pdo();
        $plain = 'agt_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $plain);
        $now = time();
        $expires = date('Y-m-d H:i:s', $now + $ttl);
        $pdo->prepare("INSERT INTO agent_token (token_hash, agent_code, task_id, scope_json, issued_by, issued_at, expires_at)
                       VALUES (?,?,?,?,?,?,?)")
            ->execute([$hash, $agentCode, $taskId, json_encode(array_values($scope), JSON_UNESCAPED_UNICODE),
                $issuedBy, date('Y-m-d H:i:s', $now), $expires]);
        $id = (int) $pdo->lastInsertId();
        return ['ok' => true, 'token' => $plain, 'token_id' => $id, 'agent_code' => $agentCode,
            'task_id' => $taskId, 'scope' => array_values($scope), 'expires_at' => $expires, 'ttl_sec' => $ttl];
    }

    /**
     * 校验：令牌有效 + 未过期 + 未回收 + 含所需 scope，通过时计数 +1。
     * fail-closed：任何一项不满足即 ok=false。
     */
    public static function verify(string $token, string $needScope = ''): array
    {
        $token = trim($token);
        if ($token === '') { return ['ok' => false, 'reason' => 'EMPTY']; }
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM agent_token WHERE token_hash=?");
        $st->execute([hash('sha256', $token)]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return ['ok' => false, 'reason' => 'UNKNOWN_TOKEN']; }
        if (trim((string) ($r['revoked_at'] ?? '')) !== '') { return ['ok' => false, 'reason' => 'REVOKED', 'revoked_at' => $r['revoked_at']]; }
        if (strtotime((string) $r['expires_at']) < time()) { return ['ok' => false, 'reason' => 'EXPIRED', 'expires_at' => $r['expires_at']]; }
        $scope = json_decode((string) $r['scope_json'], true) ?: [];
        $need = trim($needScope);
        $needBits = $need === '' ? [] : array_filter(array_map('trim', explode(',', $need)));
        $lacks = [];
        foreach ($needBits as $nb) {
            $hit = false;
            foreach ($scope as $s) {
                if ($s === $nb || $s === '*' || (substr((string) $s, -1) === '*' && strpos($nb, rtrim((string) $s, '*')) === 0)) { $hit = true; break; }
            }
            if (!$hit) { $lacks[] = $nb; }
        }
        if ($lacks) { return ['ok' => false, 'reason' => 'SCOPE_DENIED', 'lacks' => $lacks, 'scope' => $scope]; }
        $pdo->prepare("UPDATE agent_token SET last_used_at=?, use_count=use_count+1 WHERE id=?")
            ->execute([date('Y-m-d H:i:s'), (int) $r['id']]);
        return ['ok' => true, 'agent_code' => $r['agent_code'], 'task_id' => $r['task_id'],
            'scope' => $scope, 'issued_by' => $r['issued_by'], 'token_id' => (int) $r['id']];
    }

    /** 回收（任务结束必调）：按 id 或按 task_id */
    public static function revoke(int $id, string $by = ''): bool
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare("UPDATE agent_token SET revoked_at=?, revoked_by=? WHERE id=? AND revoked_at IS NULL");
        $st->execute([date('Y-m-d H:i:s'), $by, $id]);
        return $st->rowCount() > 0;
    }

    /** 任务结束批量回收；返回回收条数 */
    public static function revokeByTask(string $taskId, string $by = ''): int
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare("UPDATE agent_token SET revoked_at=?, revoked_by=? WHERE task_id=? AND revoked_at IS NULL");
        $st->execute([date('Y-m-d H:i:s'), $by, $taskId]);
        return $st->rowCount();
    }

    /** 清理过期未回收的（定时任务用）；返回条数 */
    public static function sweepExpired(): int
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare("UPDATE agent_token SET revoked_at=?, revoked_by='sweep'
                             WHERE revoked_at IS NULL AND expires_at < ?");
        $st->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
        return $st->rowCount();
    }

    /** 现状统计（给验收用：有没有"常驻未回收"的令牌） */
    public static function stats(): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        return [
            'total' => (int) $pdo->query("SELECT COUNT(*) FROM agent_token")->fetchColumn(),
            'active' => (int) $pdo->query("SELECT COUNT(*) FROM agent_token WHERE revoked_at IS NULL AND expires_at >= " . $pdo->quote($now))->fetchColumn(),
            'revoked' => (int) $pdo->query("SELECT COUNT(*) FROM agent_token WHERE revoked_at IS NOT NULL")->fetchColumn(),
            'leaked_unrevoked' => (int) $pdo->query("SELECT COUNT(*) FROM agent_token WHERE revoked_at IS NULL AND expires_at < " . $pdo->quote($now))->fetchColumn(),
        ];
    }
}
