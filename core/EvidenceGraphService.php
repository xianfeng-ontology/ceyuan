<?php
/**
 * EvidenceGraphService · 文档 → 实体/关系/证据 入图（批次 A · P0-② · 2026-11-30）
 * 对标 lumimax DEN（实体—事件—关系—证据），复用本地 entity_alias / term_catalog 消歧。
 *
 * 铁律：
 *  - 默认 local 词典识别，不外发任何业务文档；
 *  - llm 抽取须显式授权 CEYUAN_LLM_OUTBOUND=1，且端点为本地/内网或已授权云端；
 *  - AI 抽取结果一律 status=pending，必须人工 decide 后才 promote 入图；
 *  - 所有写入幂等（note 携带 evidence id 去重）。
 */
/* 依赖加载须在幂等守卫之前：PHP 8.5 对 final class 提前绑定，
   若守卫在前会因 class_exists 已为 true 而 return，连带跳过 require。 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/OntoService.php';
require_once __DIR__ . '/KbIncrementService.php';

if (class_exists('EvidenceGraphService', false)) { return; }

final class EvidenceGraphService
{
    /** 幂等建表：证据块（含人工裁决状态） */
    public static function ensureTables(): void
    {
        $pdo = Database::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS kb_evidence (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kb_doc_id INTEGER NOT NULL,
            chunk_index INTEGER NOT NULL,
            entity TEXT NOT NULL,
            canonical TEXT NOT NULL,
            entity_type TEXT NOT NULL DEFAULT '',
            relation TEXT NOT NULL DEFAULT 'mentions',
            target TEXT NOT NULL DEFAULT '',
            quote TEXT NOT NULL DEFAULT '',
            source_mode TEXT NOT NULL DEFAULT 'local',
            confidence REAL NOT NULL DEFAULT 1.0,
            status TEXT NOT NULL DEFAULT 'pending',
            decided_by TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_kb_evidence_doc ON kb_evidence(kb_doc_id, chunk_index)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_kb_evidence_status ON kb_evidence(status)");
    }

    /** 本地词典：已裁决别名 + 认证术语（不外发） */
    private static function localDictionary(): array
    {
        $pdo = Database::pdo();
        $dict = [];
        foreach ($pdo->query("SELECT alias, canonical FROM entity_alias WHERE decided_by<>'待裁决' AND alias<>''") as $r) {
            $a = trim((string) $r['alias']);
            if ($a !== '') { $dict[$a] = (string) $r['canonical']; }
        }
        foreach ($pdo->query("SELECT term FROM term_catalog WHERE status='certified' AND term<>''") as $r) {
            $t = trim((string) $r['term']);
            if (mb_strlen($t, 'UTF-8') >= 2) { $dict[$t] = $t; }
        }
        return $dict;
    }

    /** 分块（与 VectorService 同口径：~500 字/块，保留块号供溯源） */
    private static function chunks(string $content): array
    {
        $out = [];
        $len = mb_strlen($content, 'UTF-8');
        for ($i = 0; $i < $len; $i += 500) { $out[] = mb_substr($content, $i, 500, 'UTF-8'); }
        return $out ?: [$content];
    }

    /** LLM 出域闸门：外部端点默认禁止 */
    private static function llmAllowed(array $m): bool
    {
        if (getenv('CEYUAN_LLM_OUTBOUND') !== '1') { return false; }
        $url = strtolower(trim((string) ($m['base_url'] ?? '')));
        if ($url === '') { return false; }
        return (bool) preg_match('#^https?://(127\.0\.0\.1|localhost|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)#', $url);
    }

    /** 从单篇文档抽取证据（默认 local；llm 需授权且仅本地端点） */
    public static function extract(int $docId, string $mode = 'local', bool $force = false): array
    {
        self::ensureTables();
        KbIncrementService::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT id, title, content, content_hash FROM kb_docs WHERE id=?');
        $st->execute([$docId]);
        $doc = $st->fetch(PDO::FETCH_ASSOC);
        if (!$doc) { return ['ok' => false, 'error' => '文档不存在']; }
        $content = (string) ($doc['content'] ?? '');
        if (trim($content) === '') { return ['ok' => false, 'error' => '文档内容为空']; }
        $hash = (string) ($doc['content_hash'] ?? '') !== ''
            ? (string) $doc['content_hash']
            : KbIncrementService::hash((string) $doc['title'], $content);
        /* ⑦：内容未变则跳过抽取；force 时才重跑（旧 pending 证据标 stale，防误入图）。 */
        if (!$force && !KbIncrementService::needEvidence($doc)) {
            return ['ok' => true, 'doc_id' => $docId, 'mode' => $mode, 'created' => 0, 'skipped' => 0, 'unchanged' => true];
        }
        if (!$force) {
            $pdo->prepare("UPDATE kb_evidence SET status='stale' WHERE kb_doc_id=? AND status='pending'")->execute([$docId]);
        }

        if ($mode === 'llm') {
            $m = Database::pdo()->query("SELECT * FROM model_pool WHERE mtype='llm' AND enabled=1 AND status='passed' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (!$m || !self::llmAllowed($m)) {
                return ['ok' => false, 'error' => 'OUTBOUND_BLOCKED: LLM 抽取需 CEYUAN_LLM_OUTBOUND=1 且本地/内网端点', 'mode' => 'llm'];
            }
            return ['ok' => false, 'error' => 'LLM 抽取通道待接入（本批先落地 local 词典通道）', 'mode' => 'llm'];
        }

        $dict = self::localDictionary();
        if (!$dict) { return ['ok' => false, 'error' => '本地词典为空（entity_alias/term_catalog 无可用条目）']; }
        $insert = $pdo->prepare("INSERT INTO kb_evidence
            (kb_doc_id, chunk_index, entity, canonical, entity_type, relation, target, quote, source_mode, confidence, status)
            VALUES (?,?,?,?,?,?,?,?,?,?,'pending')");
        $n = 0; $skipped = 0;
        foreach (self::chunks($content) as $ci => $chunk) {
            $found = [];
            foreach ($dict as $alias => $canonical) {
                if (mb_strpos($chunk, (string) $alias, 0, 'UTF-8') !== false) {
                    $found[$canonical] = (string) $canonical;
                }
            }
            if (!$found) { continue; }
            $found = array_slice(array_values($found), 0, 12, true); // 防爆：单块最多 12 实体
            foreach ($found as $entity) {
                $canonical = OntoService::canonical($entity);
                $pos = mb_strpos($chunk, $entity, 0, 'UTF-8');
                $quote = mb_substr($chunk, max(0, (int) $pos - 12), 60, 'UTF-8');
                $dup = $pdo->prepare("SELECT COUNT(*) FROM kb_evidence WHERE kb_doc_id=? AND chunk_index=? AND entity=? AND relation='mentions'");
                $dup->execute([$docId, $ci, $entity]);
                if ((int) $dup->fetchColumn() > 0) { $skipped++; continue; }
                $insert->execute([$docId, $ci, $entity, $canonical, 'entity', 'mentions', $canonical, $quote, 'local', 1.0]);
                $n++;
            }
            // 同块共现 → co_occurs（供多跳遍历；最多 6 对）
            $pairs = 0;
            foreach ($found as $a) {
                foreach ($found as $b) {
                    if ($a === $b || $pairs >= 6) { continue; }
                    $ca = OntoService::canonical($a); $cb = OntoService::canonical($b);
                    $dup = $pdo->prepare("SELECT COUNT(*) FROM kb_evidence WHERE kb_doc_id=? AND chunk_index=? AND entity=? AND target=? AND relation='co_occurs'");
                    $dup->execute([$docId, $ci, $ca, $cb]);
                    if ((int) $dup->fetchColumn() > 0) { continue; }
                    $insert->execute([$docId, $ci, $ca, $ca, 'entity', 'co_occurs', $cb, mb_substr($chunk, 0, 60, 'UTF-8'), 'local', 0.8]);
                    $n++; $pairs++;
                }
            }
        }
        KbIncrementService::markEvidence($docId, $hash, $n);
        return ['ok' => true, 'doc_id' => $docId, 'mode' => 'local', 'created' => $n, 'skipped' => $skipped, 'content_hash' => $hash];
    }

    /** 待裁队列（人工闸） */
    public static function pending(int $limit = 20): array
    {
        self::ensureTables();
        $n = max(1, min(100, $limit));
        return Database::pdo()->query("SELECT id, kb_doc_id, chunk_index, entity, canonical, relation, target, quote, confidence
            FROM kb_evidence WHERE status='pending' ORDER BY id LIMIT {$n}")->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 人工裁决：confirm / reject（AI 不自报通过） */
    public static function decide(int $id, string $decision, string $actor): array
    {
        self::ensureTables();
        if (!in_array($decision, ['confirm', 'reject'], true)) { return ['ok' => false, 'error' => 'decision 仅 confirm/reject']; }
        if (trim($actor) === '') { return ['ok' => false, 'error' => '裁决人不能为空']; }
        $status = $decision === 'confirm' ? 'confirmed' : 'rejected';
        $pdo = Database::pdo();
        $st = $pdo->prepare('UPDATE kb_evidence SET status=?, decided_by=? WHERE id=? AND status="pending"');
        $st->execute([$status, $actor, $id]);
        return ['ok' => $st->rowCount() > 0, 'id' => $id, 'status' => $status, 'actor' => $actor];
    }

    /** 已确认证据入图：kb_relation + kb_lineage + meta_relation（幂等，note 带 evidence id） */
    public static function promote(int $id): array
    {
        self::ensureTables();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT * FROM kb_evidence WHERE id=? AND status='confirmed'");
        $st->execute([$id]);
        $e = $st->fetch(PDO::FETCH_ASSOC);
        if (!$e) { return ['ok' => false, 'error' => '证据不存在或未确认']; }
        $note = 'evidence:#' . $id;
        $docId = (int) $e['kb_doc_id'];
        $entity = (string) $e['canonical'];
        $target = (string) $e['target'];
        $rel = (string) $e['relation'];

        $done = [];
        // 文档级证据链
        $chk = $pdo->prepare("SELECT COUNT(*) FROM kb_relation WHERE note=?");
        $chk->execute([$note]);
        if ((int) $chk->fetchColumn() === 0) {
            $pdo->prepare("INSERT INTO kb_relation (entry_id, rel_type, target_type, target_id, target_label, note, created_at)
                VALUES (?,?,'entity',0,?,?,datetime('now','localtime'))")
                ->execute([$docId, $rel, $target !== '' ? $target : $entity, $note]);
            $done[] = 'kb_relation';
        }
        // 文档 → 实体血缘（去重 note 必须与写入值完全一致）
        $noteLineage = $note . ':' . $entity;
        $chk = $pdo->prepare("SELECT COUNT(*) FROM kb_lineage WHERE note=?");
        $chk->execute([$noteLineage]);
        if ((int) $chk->fetchColumn() === 0) {
            $pdo->prepare("INSERT INTO kb_lineage (from_biz, from_id, to_biz, to_id, relation, weight, note, created_at)
                VALUES ('kb_doc',?,'entity',0,?,1.0,?,datetime('now','localtime'))")
                ->execute([$docId, $rel, $noteLineage]);
            $done[] = 'kb_lineage';
        }
        // 实体 → 实体图边（供 OntoService::traverse 多跳）
        if ($rel === 'co_occurs' && $entity !== '' && $target !== '' && $entity !== $target) {
            $note2 = $note . ':meta';
            $chk = $pdo->prepare("SELECT COUNT(*) FROM meta_relation WHERE source=?");
            $chk->execute([$note2]);
            if ((int) $chk->fetchColumn() === 0) {
                $pdo->prepare("INSERT INTO meta_relation (from_entity, to_entity, relation_type, strength, source, domain, note, created_at)
                    VALUES (?,?,'co_occurs',0.8,?,'知识',?,datetime('now','localtime'))")
                    ->execute([$entity, $target, $note2, $note]);
                $done[] = 'meta_relation';
            }
        }
        return ['ok' => true, 'id' => $id, 'written' => $done];
    }

    /** 统计 */
    public static function stats(): array
    {
        self::ensureTables();
        $pdo = Database::pdo();
        $by = [];
        foreach ($pdo->query("SELECT status, COUNT(*) c FROM kb_evidence GROUP BY status") as $r) { $by[(string) $r['status']] = (int) $r['c']; }
        return ['by_status' => $by, 'kb_relation' => (int) $pdo->query('SELECT COUNT(*) FROM kb_relation')->fetchColumn(),
            'kb_lineage' => (int) $pdo->query('SELECT COUNT(*) FROM kb_lineage')->fetchColumn(),
            'meta_relation' => (int) $pdo->query('SELECT COUNT(*) FROM meta_relation')->fetchColumn()];
    }
}
