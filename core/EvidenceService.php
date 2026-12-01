<?php
/**
 * EvidenceService —— 证据层（S1/S2，2026-11-30）
 * ============================================================================
 * ⚠️ DEPRECATED（2026-12-01 收尾决议 · 阿舟）：**正本已改为仓内 `core/EvidenceGraphService.php`**
 *    （有 ensureSchema 自建 kb_evidence、幂等 upsert、字段级状态 stale/pending，已随 B1 回拉入本机）。
 *    本文件仅为历史兼容保留（`routes/evidence.php` 仍在用）：不删、不改逻辑、不新增功能；
 *    新代码一律调 EvidenceGraphService。待 routes/evidence.php 迁到正本后，本文件再行下线。
 * ============================================================================
 * 对标 lumimax 的"结论可溯源"，落到我们自己的骨架：
 *   · search()    混合检索的关键词一路（FTS5 trigram；不可用降级 LIKE）
 *   · addAnchor() 结论挂证据；**quote 必须逐字出现在块里**，否则拒（防"编引用"）
 *   · answer()    "带证据的回答"唯一入口：**无锚不许落回答**（fail-closed）
 *   · stale()     S3 预备：按 chunk 反查受影响 subject
 */
require_once __DIR__ . '/Database.php';

final class EvidenceService
{
    private static function pdo(): PDO { return Database::pdo(); }

    /** 归一化：去多余空白，便于逐字比对 */
    private static function norm(string $s): string
    {
        $s = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $s);
        $s = preg_replace('/[ \t]+/u', ' ', $s);
        $s = preg_replace('/\n{2,}/u', "\n", $s);
        return trim($s);
    }

    /** 关键词检索（trigram FTS；失败降级 LIKE） */
    public static function search(string $q, int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        $q = trim($q);
        if ($q === '') return ['ok' => false, 'error' => 'q 必填', 'rows' => []];
        $pdo = self::pdo();
        $rows = [];
        $mode = 'fts';
        try {
            $hasFts = (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE name='kb_chunk_fts'")->fetchColumn() > 0;
            if (!$hasFts) throw new RuntimeException('no fts');
            /* trigram 需要 >=3 字符；短语用双引号包裹 */
            $m = (mb_strlen($q) >= 3) ? '"' . str_replace('"', '', $q) . '"' : $q;
            $st = $pdo->prepare("SELECT c.chunk_id, c.doc_id, c.seq, c.text, c.section, c.char_start, c.char_end,
                                        d.title, d.source
                                 FROM kb_chunk_fts f
                                 JOIN kb_chunk c ON c.chunk_id = f.chunk_id
                                 LEFT JOIN kb_docs d ON d.id = c.doc_id
                                 WHERE kb_chunk_fts MATCH ?
                                 ORDER BY rank LIMIT " . $limit);
            $st->execute([$m]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $mode = 'like';
            $st = $pdo->prepare("SELECT c.chunk_id, c.doc_id, c.seq, c.text, c.section, c.char_start, c.char_end,
                                        d.title, d.source
                                 FROM kb_chunk c LEFT JOIN kb_docs d ON d.id = c.doc_id
                                 WHERE c.text LIKE ? ORDER BY c.chunk_id LIMIT " . $limit);
            $st->execute(['%' . $q . '%']);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        }
        return ['ok' => true, 'mode' => $mode, 'count' => count($rows), 'rows' => $rows];
    }

    /** 挂锚点：quote 必须逐字出现在块中（否则拒绝） */
    public static function addAnchor(string $subject, int $chunkId, string $quote, string $by = ''): array
    {
        $subject = trim($subject);
        if ($subject === '' || $chunkId <= 0) return ['ok' => false, 'error' => 'subject 与 chunk_id 必填'];
        $pdo = self::pdo();
        $st = $pdo->prepare('SELECT text, doc_id, sha256 FROM kb_chunk WHERE chunk_id=?');
        $st->execute([$chunkId]);
        $c = $st->fetch(PDO::FETCH_ASSOC);
        if (!$c) return ['ok' => false, 'error' => '块不存在'];

        $quote = trim($quote);
        if ($quote !== '') {
            $hit = mb_strpos(self::norm((string)$c['text']), self::norm($quote));
            if ($hit === false) {
                return ['ok' => false, 'code' => 'QUOTE_MISMATCH',
                    'error' => '引用与原文不一致（证据不成立）—— 请原样引用块内文字'];
            }
        }
        $now = date('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO evidence_anchor (subject,chunk_id,quote,created_by,created_at) VALUES (?,?,?,?,?)')
            ->execute([$subject, $chunkId, $quote, $by, $now]);
        $id = (int)$pdo->lastInsertId();
        return ['ok' => true, 'anchor_id' => $id, 'subject' => $subject, 'chunk_id' => $chunkId,
                'doc_id' => (int)$c['doc_id'], 'chunk_sha' => (string)$c['sha256']];
    }

    /** 列出某主体的全部证据（含原文与出处） */
    public static function anchorsOf(string $subject): array
    {
        $st = self::pdo()->prepare("SELECT a.anchor_id, a.subject, a.quote, a.created_at, a.created_by,
                                           c.chunk_id, c.doc_id, c.seq, c.char_start, c.char_end, c.sha256,
                                           d.title, d.source
                                    FROM evidence_anchor a
                                    JOIN kb_chunk c ON c.chunk_id=a.chunk_id
                                    LEFT JOIN kb_docs d ON d.id=c.doc_id
                                    WHERE a.subject=? ORDER BY a.anchor_id");
        $st->execute([$subject]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 校验：锚点 quote 是否仍逐字存在于块内（防块被改后证据失效） */
    public static function verify(int $anchorId): array
    {
        $pdo = self::pdo();
        $st = $pdo->prepare('SELECT a.anchor_id, a.subject, a.quote, c.text, c.sha256 FROM evidence_anchor a JOIN kb_chunk c ON c.chunk_id=a.chunk_id WHERE a.anchor_id=?');
        $st->execute([$anchorId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) return ['ok' => false, 'error' => '锚点不存在'];
        $quote = trim((string)$r['quote']);
        if ($quote === '') return ['ok' => true, 'anchor_id' => $anchorId, 'verified' => false, 'note' => '空引用（仅指向块，未逐字引用）'];
        $ok = mb_strpos(self::norm((string)$r['text']), self::norm($quote)) !== false;
        return ['ok' => true, 'anchor_id' => $anchorId, 'verified' => $ok,
                'subject' => (string)$r['subject'], 'chunk_sha' => (string)$r['sha256'],
                'note' => $ok ? '引用逐字存在' : '引用已不在块内（原文被改？）'];
    }

    /** 带证据的回答（唯一入口）：无锚点 ⇒ 拒（fail-closed） */
    public static function answer(string $subject, array $anchorIds, string $text, string $by = ''): array
    {
        $anchorIds = array_values(array_filter(array_map('intval', $anchorIds), fn($x) => $x > 0));
        if (!$anchorIds) return ['ok' => false, 'code' => 'NO_EVIDENCE', 'error' => '无证据锚点，不许落"带结论的回答"'];
        $st = self::pdo()->prepare('SELECT COUNT(*) FROM evidence_anchor WHERE anchor_id IN (' . implode(',', $anchorIds) . ')');
        $st->execute();
        if ((int)$st->fetchColumn() !== count($anchorIds)) return ['ok' => false, 'error' => '存在无效锚点'];
        return ['ok' => true, 'subject' => $subject, 'anchors' => $anchorIds, 'text_len' => mb_strlen($text), 'by' => $by];
    }

    /** S3 预备：某块被引用到的全部主体（改文档 ⇒ 反查受影响结论） */
    public static function staleByChunk(int $chunkId): array
    {
        $st = self::pdo()->prepare('SELECT DISTINCT subject FROM evidence_anchor WHERE chunk_id=?');
        $st->execute([$chunkId]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    }
}
