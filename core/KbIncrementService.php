<?php
/**
 * KbIncrementService · 知识库增量更新与检查点（批次 C · P2-⑦ · 2026-11-30）
 * ------------------------------------------------------------------
 * - kb_docs.content_hash：标题+正文指纹（幂等 upsert 时识别真实变更）
 * - kb_index_checkpoint：按文档记录向量/证据已处理到的 content_hash
 * - bootstrap()：一次性回填存量文档，不重复重算已有 v_embed
 * 铁律：只落本地库；不调用外部服务；不改动业务数据（只写索引元数据）。
 */
require_once __DIR__ . '/Database.php';

if (class_exists('KbIncrementService', false)) { return; }

final class KbIncrementService
{
    /** 幂等建列/建表（旧库可安全升级） */
    public static function ensureSchema(): void
    {
        $pdo = Database::pdo();
        if ((int) $pdo->query("SELECT COUNT(*) FROM pragma_table_info('kb_docs') WHERE name='content_hash'")->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE kb_docs ADD COLUMN content_hash TEXT NOT NULL DEFAULT ''");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS kb_index_checkpoint (
            kb_doc_id INTEGER PRIMARY KEY,
            content_hash TEXT NOT NULL DEFAULT '',
            vector_hash TEXT NOT NULL DEFAULT '',
            vector_at TEXT,
            vector_chunks INTEGER NOT NULL DEFAULT 0,
            evidence_hash TEXT NOT NULL DEFAULT '',
            evidence_at TEXT,
            evidence_count INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT
        )");
        // 旧库升级：向量与证据必须各自记指纹，不能共用一个 content_hash
        $cols = array_column($pdo->query("pragma table_info('kb_index_checkpoint')")->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array('vector_hash', $cols, true)) { $pdo->exec("ALTER TABLE kb_index_checkpoint ADD COLUMN vector_hash TEXT NOT NULL DEFAULT ''"); }
        if (!in_array('evidence_hash', $cols, true)) { $pdo->exec("ALTER TABLE kb_index_checkpoint ADD COLUMN evidence_hash TEXT NOT NULL DEFAULT ''"); }
    }

    /** 内容指纹：标题 + 正文（dtype/source/biz_id 是唯一键的一部分，不参与指纹） */
    public static function hash(string $title, string $content): string
    {
        return hash('sha256', $title . "\n" . $content);
    }

    /** 存量回填：补 content_hash；已有 v_embed 的文档直接登记检查点，避免全量重算 */
    public static function bootstrap(): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $rows = $pdo->query('SELECT id, title, content, v_embed, content_hash FROM kb_docs')->fetchAll(PDO::FETCH_ASSOC);
        $hashFill = 0; $cpFill = 0;
        $up = $pdo->prepare('UPDATE kb_docs SET content_hash=? WHERE id=? AND (content_hash IS NULL OR content_hash=\'\')');
        $ins = $pdo->prepare('INSERT OR IGNORE INTO kb_index_checkpoint (kb_doc_id, content_hash, vector_hash, vector_at, vector_chunks, updated_at)
            VALUES (?,?,?,datetime(\'now\',\'localtime\'),?,datetime(\'now\',\'localtime\'))');
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $h = self::hash((string) $r['title'], (string) $r['content']);
            if ((string) ($r['content_hash'] ?? '') === '') {
                $up->execute([$h, $id]);
                $hashFill += $up->rowCount();
            } else { $h = (string) $r['content_hash']; }
            $vecs = json_decode((string) ($r['v_embed'] ?? ''), true) ?: [];
            if (!$vecs) { continue; }
            $ins->execute([$id, $h, $h, count($vecs)]);
            $cpFill += $ins->rowCount();
        }
        return ['docs' => count($rows), 'hash_filled' => $hashFill, 'checkpoint_filled' => $cpFill];
    }

    /** 读取检查点行 */
    public static function checkpoint(int $docId): ?array
    {
        self::ensureSchema();
        $st = Database::pdo()->prepare('SELECT * FROM kb_index_checkpoint WHERE kb_doc_id=?');
        $st->execute([$docId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 统一取当前内容指纹 */
    private static function currentHash(array $doc): string
    {
        $h = (string) ($doc['content_hash'] ?? '');
        return $h !== '' ? $h : self::hash((string) ($doc['title'] ?? ''), (string) ($doc['content'] ?? ''));
    }

    /** 向量是否需要重算（独立看 vector_hash，不受证据检查点影响） */
    public static function needVector(array $doc): bool
    {
        self::ensureSchema();
        $h = self::currentHash($doc);
        $cp = self::checkpoint((int) ($doc['id'] ?? 0));
        if (!$cp || (string) ($cp['vector_hash'] ?? '') !== $h) { return true; }
        return trim((string) ($doc['v_embed'] ?? '')) === '';
    }

    /** 证据抽取是否需要重跑（独立看 evidence_hash，不受向量索引影响） */
    public static function needEvidence(array $doc): bool
    {
        self::ensureSchema();
        $h = self::currentHash($doc);
        $cp = self::checkpoint((int) ($doc['id'] ?? 0));
        return !$cp || (string) ($cp['evidence_hash'] ?? '') !== $h;
    }

    /** 登记向量检查点（不覆盖证据字段） */
    public static function markVector(int $docId, string $hash, int $chunks): void
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO kb_index_checkpoint (kb_doc_id, content_hash, vector_hash, vector_at, vector_chunks, updated_at)
            VALUES (?,?,?,datetime(\'now\',\'localtime\'),?,datetime(\'now\',\'localtime\'))
            ON CONFLICT(kb_doc_id) DO UPDATE SET content_hash=excluded.content_hash,
              vector_hash=excluded.vector_hash, vector_at=excluded.vector_at,
              vector_chunks=excluded.vector_chunks, updated_at=excluded.updated_at')
            ->execute([$docId, $hash, $hash, $chunks]);
    }

    /** 登记证据检查点（不覆盖向量字段） */
    public static function markEvidence(int $docId, string $hash, int $count): void
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO kb_index_checkpoint (kb_doc_id, content_hash, evidence_hash, evidence_at, evidence_count, updated_at)
            VALUES (?,?,?,datetime(\'now\',\'localtime\'),?,datetime(\'now\',\'localtime\'))
            ON CONFLICT(kb_doc_id) DO UPDATE SET content_hash=excluded.content_hash,
              evidence_hash=excluded.evidence_hash, evidence_at=excluded.evidence_at,
              evidence_count=excluded.evidence_count, updated_at=excluded.updated_at')
            ->execute([$docId, $hash, $hash, $count]);
    }

    /** 检查点总览（供管理页/验收回测） */
    public static function stats(): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        return [
            'docs' => (int) $pdo->query('SELECT COUNT(*) FROM kb_docs')->fetchColumn(),
            'hashed' => (int) $pdo->query("SELECT COUNT(*) FROM kb_docs WHERE content_hash<>''")->fetchColumn(),
            'checkpoints' => (int) $pdo->query('SELECT COUNT(*) FROM kb_index_checkpoint')->fetchColumn(),
            'vector_ready' => (int) $pdo->query("SELECT COUNT(*) FROM kb_index_checkpoint WHERE vector_at IS NOT NULL AND vector_at<>''")->fetchColumn(),
            'evidence_ready' => (int) $pdo->query("SELECT COUNT(*) FROM kb_index_checkpoint WHERE evidence_at IS NOT NULL AND evidence_at<>''")->fetchColumn(),
        ];
    }
}
