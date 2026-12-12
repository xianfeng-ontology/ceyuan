<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🧯 KbFailureService · 失效案例库（四段式 · 2026-12-09）
 * ============================================================================
 * 依据：外部文章《智能工厂·产品数字化设计》——失效案例库必须四段式：
 *   **失效模式 → 原因 → 对策 → 验证**；「四段缺一不算入库」。
 * 实测：我方 dtype 无 failure 类（0 条），而食品研发恰恰最需要（口感失败、稳定性失败、
 *   保质期不达标、供应商批次波动）——这类"踩过的坑"是最值钱的知识资产。
 * 设计要点：
 *   ① 复用 `KbService::add()` 写 kb_docs（同一套 bigram 分词 + 增量索引 + content_hash），
 *      **不另立检索通路**；四段另存专列，供结构化展示与校验。
 *   ② content 由四段拼装（【失效模式】…【原因】…【对策】…【验证】…）⇒ 检索命中的是完整语义。
 *   ③ 入库硬约束：四段全非空 + 标题非空；缺段返回明确缺失清单，不静默放行。
 *   ④ 默认 kb_certified=0（未经人认证，不当权威）；kb_owner 必填（谁负责这条经验）。
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/KbService.php';

class KbFailureService
{
    /** 四段（键 => 中文名）——顺序即展示与校验顺序 */
    public const SEGMENTS = [
        'failure_mode'   => '失效模式',
        'failure_cause'  => '原因',
        'failure_fix'    => '对策',
        'failure_verify' => '验证',
    ];

    /** 缺哪几段（返回中文名数组；空数组=齐了） */
    public static function missing(array $d): array
    {
        $miss = [];
        foreach (self::SEGMENTS as $k => $cn) {
            if (trim((string) ($d[$k] ?? '')) === '') { $miss[] = $cn; }
        }
        return $miss;
    }

    /** 四段拼装成可检索正文 */
    public static function compose(array $d): string
    {
        $p = [];
        foreach (self::SEGMENTS as $k => $cn) {
            $p[] = '【' . $cn . '】' . trim((string) ($d[$k] ?? ''));
        }
        return implode("\n", $p);
    }

    /**
     * 入库（四段缺一即拒）。
     * @param array $d title / failure_mode / failure_cause / failure_fix / failure_verify / owner / domain / source
     * @return array{ok:bool,doc_id?:int,missing?:array,error?:string}
     */
    public static function save(array $d, string $user = ''): array
    {
        $title = trim((string) ($d['title'] ?? ''));
        $owner = trim((string) ($d['owner'] ?? $user));
        if ($title === '') { return ['ok' => false, 'error' => '标题必填（建议按工程师问法写，如「酱体发苦是什么原因」）']; }
        $miss = self::missing($d);
        if ($miss) {
            return ['ok' => false, 'missing' => $miss,
                'error' => '失效案例必须四段齐全，缺：' . implode('、', $miss) . '（缺一不入库）'];
        }
        if ($owner === '') { return ['ok' => false, 'error' => '责任人（owner）必填：没人负责的经验等于不存在']; }

        $content = self::compose($d);
        $domain = (string) ($d['domain'] ?? '质量');
        $source = (string) ($d['source'] ?? 'kb_failure');
        $bizId = (int) ($d['biz_id'] ?? 0);
        if ($bizId <= 0) { $bizId = abs((int) crc32($title)) % 2000000000; }

        /* ① 走既有知识库通路（bigram 分词 + 增量索引 + 冲突覆盖） */
        $r = KbService::add('failure', $source, $bizId, $title, $content, 1.2, $domain);
        $docId = (int) ($r['doc_id'] ?? 0);
        if ($docId <= 0) { return ['ok' => false, 'error' => '写入 kb_docs 失败']; }

        /* ② 回填四段专列 + 元数据（kb_class/kb_owner/kb_version；未认证） */
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE kb_docs SET failure_mode=?, failure_cause=?, failure_fix=?, failure_verify=?,
                        kb_class='failure', kb_owner=?, kb_version=COALESCE(kb_version,1), kb_certified=COALESCE(kb_certified,0),
                        updated_at=datetime('now','localtime') WHERE id=?")
            ->execute([trim((string) $d['failure_mode']), trim((string) $d['failure_cause']),
                trim((string) $d['failure_fix']), trim((string) $d['failure_verify']), $owner, $docId]);
        try {
            require_once __DIR__ . '/OpLogService.php';
            OpLogService::log('insert', 'kb_docs', $docId, '失效案例入库（四段齐全）：' . mb_substr($title, 0, 60), ['module' => 'kb:failure']);
        } catch (Throwable $e) {}
        return ['ok' => true, 'doc_id' => $docId, 'title' => $title, 'owner' => $owner, 'changed' => !empty($r['changed'])];
    }

    /** 列失效案例（含四段） */
    public static function list(int $limit = 50): array
    {
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, title, failure_mode, failure_cause, failure_fix, failure_verify,
                                    COALESCE(kb_owner,'') owner, COALESCE(kb_certified,0) cert, created_at
                             FROM kb_docs WHERE dtype='failure' ORDER BY id DESC LIMIT ?");
        $st->execute([max(1, min(500, $limit))]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 体检：条数 + 四段完整率（供 lint/验收） */
    public static function stats(): array
    {
        $pdo = Database::pdo();
        $total = (int) $pdo->query("SELECT COUNT(*) FROM kb_docs WHERE dtype='failure'")->fetchColumn();
        $complete = (int) $pdo->query("SELECT COUNT(*) FROM kb_docs WHERE dtype='failure'
            AND COALESCE(failure_mode,'')<>'' AND COALESCE(failure_cause,'')<>''
            AND COALESCE(failure_fix,'')<>'' AND COALESCE(failure_verify,'')<>''")->fetchColumn();
        $owned = (int) $pdo->query("SELECT COUNT(*) FROM kb_docs WHERE dtype='failure' AND COALESCE(kb_owner,'')<>''")->fetchColumn();
        return ['total' => $total, 'complete' => $complete, 'owned' => $owned,
            'complete_rate' => $total > 0 ? round(100 * $complete / $total, 1) : 0];
    }
}
