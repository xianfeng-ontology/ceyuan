<?php
/**
 * AiScopeService —— 第4件：AI 取数的权限交集（2026-12-03）
 * ============================================================================
 * 原则（老路口径：**AI 的权限必须可控**）：
 *   1. **默认最小**：没有 ACL 记录的数据 = 不可见（fail-closed）
 *   2. **两级判定**：先看"人能不能看这类数据"（身份域），再看"这份数据准不准看"（ACL）
 *   3. **交集**：AI 以"代问"（on_behalf_of）方式取数时，
 *      权限 = **提问者 ∩ 被代表者**；任一为无 ⇒ 拒绝（不取并集）
 *   4. **可解释**：拒绝必须给出理由（visibility / owner / 交集为空），不许静默吞
 *
 * 可见性四档：
 *   public      登录即可（对外可公开的内容）
 *   internal    登录即可（企业内部默认档）
 *   restricted  仅 owner 本人；他人代问时须"交集"里也有该 owner 的授权
 *   secret      仅 allow_users 名单内的人；代问不放宽
 */
require_once __DIR__ . '/Database.php';

final class AiScopeService
{
    public const VIS = ['public', 'internal', 'restricted', 'secret'];

    private static function pdo(): PDO { return Database::pdo(); }

    /** 解析一个人的身份与授权面 */
    public static function subjectScope(string $user): array
    {
        $user = trim($user);
        if ($user === '') return ['user' => '', 'exists' => false, 'is_admin' => false, 'roles' => [], 'apps' => []];
        $pdo = self::pdo();
        $st = $pdo->prepare('SELECT username, role, status FROM portal_users WHERE username=?');
        $st->execute([$user]);
        $u = $st->fetch(PDO::FETCH_ASSOC);
        if (!$u) return ['user' => $user, 'exists' => false, 'is_admin' => false, 'roles' => [], 'apps' => []];
        $roles = [(string)$u['role']];
        $st = $pdo->prepare('SELECT r.code FROM user_roles ur JOIN sys_roles r ON r.id=ur.role_id WHERE ur.user_id=(SELECT id FROM portal_users WHERE username=?)');
        try { $st->execute([$user]); foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $rk) if ($rk) $roles[] = (string)$rk; } catch (Throwable $e) { }
        $apps = [];
        try {
            $st = $pdo->prepare("SELECT app_code FROM app_grants WHERE enabled=1 AND target_type='user' AND target=?");
            $st->execute([$user]);
            $apps = array_values(array_filter($st->fetchAll(PDO::FETCH_COLUMN)));
        } catch (Throwable $e) { }
        return ['user' => $user, 'exists' => true, 'is_admin' => in_array('admin', $roles, true),
                'roles' => array_values(array_unique($roles)), 'apps' => $apps];
    }

    /**
     * 解析本次取数的有效作用域
     * @return array{mode:string, allow:bool, reason:string, asker:array, on_behalf:?array, apps:array}
     */
    public static function resolve(string $asker, ?string $onBehalf = null): array
    {
        $a = self::subjectScope($asker);
        if (!$a['exists']) {
            return ['mode' => 'deny', 'allow' => false, 'reason' => '提问者不存在或未登录', 'asker' => $a, 'on_behalf' => null, 'apps' => []];
        }
        $ob = null;
        if ($onBehalf !== null && trim($onBehalf) !== '' && trim($onBehalf) !== $asker) {
            $ob = self::subjectScope($onBehalf);
            if (!$ob['exists']) {
                return ['mode' => 'intersection', 'allow' => false, 'reason' => '被代表者不存在：' . $onBehalf,
                        'asker' => $a, 'on_behalf' => $ob, 'apps' => []];
            }
            /* 交集：两边都有的 app 才可用；一方为空 ⇒ 空集（不是并集） */
            $apps = array_values(array_intersect($a['apps'], $ob['apps']));
            /* 代问不放宽：提问者非 admin 且无任何交集授权 ⇒ 拒 */
            if (!$a['is_admin'] && !$apps) {
                return ['mode' => 'intersection', 'allow' => false,
                        'reason' => '交集为空：提问者与被代表者没有共同授权，AI 不得代取（不做并集放宽）',
                        'asker' => $a, 'on_behalf' => $ob, 'apps' => []];
            }
            return ['mode' => 'intersection', 'allow' => true, 'reason' => '交集授权：' . (implode(',', $apps) ?: '管理员直通'),
                    'asker' => $a, 'on_behalf' => $ob, 'apps' => $apps];
        }
        return ['mode' => 'single', 'allow' => true, 'reason' => $a['is_admin'] ? '管理员' : '本人授权',
                'asker' => $a, 'on_behalf' => null, 'apps' => $a['apps']];
    }

    /** 单份文档是否可见（fail-closed：无 ACL 记录 ⇒ 不可见） */
    public static function canSee(array $scope, int $docId): array
    {
        if (empty($scope['allow'])) return [false, $scope['reason'] ?? '作用域拒绝'];
        $pdo = self::pdo();
        $st = $pdo->prepare('SELECT visibility, owner, allow_users FROM kb_acl WHERE doc_id=?');
        $st->execute([$docId]);
        $acl = $st->fetch(PDO::FETCH_ASSOC);
        if (!$acl) return [false, '无 ACL 记录（默认不可见）'];
        $vis = (string)$acl['visibility'];
        $asker = (string)($scope['asker']['user'] ?? '');
        $ob = $scope['on_behalf']['user'] ?? null;
        if (!empty($scope['asker']['is_admin'])) return [true, 'admin'];

        if ($vis === 'public' || $vis === 'internal') return [true, $vis];
        if ($vis === 'restricted') {
            if ((string)$acl['owner'] === $asker) return [true, 'owner'];
            /* 代问：本人不能越权；即便 owner 是被代表者，也要"提问者也有权"才放 */
            if ($ob !== null && (string)$acl['owner'] === $ob && !empty($scope['apps'])) {
                return [true, '交集授权(owner=' . $ob . ')'];
            }
            return [false, 'restricted：仅归属人可见（owner=' . ($acl['owner'] ?: '未设') . '）'];
        }
        if ($vis === 'secret') {
            $allow = json_decode((string)$acl['allow_users'], true) ?: [];
            if (in_array($asker, $allow, true)) return [true, 'secret:whitelist'];
            return [false, 'secret：不在白名单'];
        }
        return [false, '未知可见性：' . $vis];
    }

    /** 批量过滤（返回可见行 + 被拦原因统计） */
    public static function filterDocs(array $rows, array $scope): array
    {
        $out = []; $blocked = [];
        foreach ($rows as $r) {
            [$ok, $why] = self::canSee($scope, (int)($r['doc_id'] ?? 0));
            if ($ok) { $r['_scope'] = $why; $out[] = $r; }
            else { $blocked[] = ['doc_id' => (int)($r['doc_id'] ?? 0), 'why' => $why]; }
        }
        return ['rows' => $out, 'blocked' => $blocked];
    }
}
