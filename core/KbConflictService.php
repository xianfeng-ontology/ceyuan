<?php
/**
 * KbConflictService · 文档级冲突检测（批次 B · P1-④ · 2026-11-30）
 * 与 term_conflicts 分离：术语层管「同词异义」，本表管「同指标跨文档取值不同」。
 *
 * 铁律：只并列暴露差异与各自出处，**不自动取一、不静默覆盖**；
 *       最终口径由人裁决（decision 必填，留痕到 decided_by）。
 */
/* 依赖加载须在幂等守卫之前（PHP 8.5 对 final class 提前绑定） */
require_once __DIR__ . '/Database.php';

if (class_exists('KbConflictService', false)) { return; }

final class KbConflictService
{
    public static function ensureTables(): void
    {
        $pdo = Database::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS kb_conflicts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            subject TEXT NOT NULL,
            kb_doc_a INTEGER NOT NULL,
            chunk_a INTEGER NOT NULL DEFAULT 0,
            value_a TEXT NOT NULL,
            kb_doc_b INTEGER NOT NULL,
            chunk_b INTEGER NOT NULL DEFAULT 0,
            value_b TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT '',
            status TEXT NOT NULL DEFAULT 'open',
            decision TEXT NOT NULL DEFAULT '',
            decided_by TEXT NOT NULL DEFAULT '',
            decided_at TEXT DEFAULT '',
            created_at TEXT NOT NULL DEFAULT (datetime('now','localtime'))
        )");
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS uk_kb_conflict
            ON kb_conflicts(subject, kb_doc_a, value_a, kb_doc_b, value_b)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_kb_conflict_status ON kb_conflicts(status)");
    }

    /** 从已入图证据中检测：同一实体在不同文档的数值/表述不同 */
    public static function detectFromEvidence(int $limit = 200): array
    {
        self::ensureTables();
        $pdo = Database::pdo();
        $n = max(1, min(500, $limit));
        $rows = $pdo->query("SELECT id, kb_doc_id, chunk_index, canonical, quote FROM kb_evidence
            WHERE status='confirmed' AND quote<>'' ORDER BY id LIMIT {$n}")->fetchAll(PDO::FETCH_ASSOC);
        $by = [];
        foreach ($rows as $r) {
            $key = (string) $r['canonical'];
            if ($key === '') { continue; }
            $by[$key][] = $r;
        }
        $new = 0;
        $ins = $pdo->prepare("INSERT OR IGNORE INTO kb_conflicts
            (subject, kb_doc_a, chunk_a, value_a, kb_doc_b, chunk_b, value_b, note)
            VALUES (?,?,?,?,?,?,?,?)");
        foreach ($by as $subject => $group) {
            if (count($group) < 2) { continue; }
            $seen = [];
            foreach ($group as $i => $a) {
                foreach ($group as $j => $b) {
                    if ($j <= $i) { continue; }
                    $da = (int) $a['kb_doc_id']; $db = (int) $b['kb_doc_id'];
                    if ($da === $db) { continue; } // 同文档内差异不算跨文档冲突
                    $qa = mb_substr((string) $a['quote'], 0, 120, 'UTF-8');
                    $qb = mb_substr((string) $b['quote'], 0, 120, 'UTF-8');
                    if ($qa === '' || $qb === '' || $qa === $qb) { continue; }
                    $va = self::extractValue($qa); $vb = self::extractValue($qb);
                    // 只登记"有数字且数值不同"或"无数字但表述明显不同"的可疑对照
                    if ($va !== '' && $vb !== '' && $va === $vb) { continue; }
                    $key = $da . '|' . $qa . '|' . $db . '|' . $qb;
                    if (isset($seen[$key])) { continue; }
                    $seen[$key] = 1;
                    $ins->execute([(string) $subject, $da, (int) $a['chunk_index'], $va !== '' ? $va : $qa,
                        $db, (int) $b['chunk_index'], $vb !== '' ? $vb : $qb,
                        '来源：kb_evidence #' . $a['id'] . ' / #' . $b['id']]);
                    if ($ins->rowCount() > 0) { $new++; }
                }
            }
        }
        return ['ok' => true, 'new_conflicts' => $new,
            'open_total' => (int) $pdo->query("SELECT COUNT(*) FROM kb_conflicts WHERE status='open'")->fetchColumn()];
    }

    /** 抽取可比数值：优先小数（如 -0.16），其次带百分号；不取年份等裸整数，避免误判 */
    private static function extractValue(string $text): string
    {
        if (preg_match('/(-?\d+\.\d+\s*%?)/u', $text, $m)) { return trim($m[1]); }
        if (preg_match('/(-?\d+\s*%)/u', $text, $m)) { return trim($m[1]); }
        return '';
    }

    /** 人工登记冲突（系统发现不了时由人补） */
    public static function add(string $subject, int $docA, string $valueA, int $docB, string $valueB, string $note, string $user): array
    {
        if (trim($subject) === '' || $docA <= 0 || $docB <= 0 || trim($valueA) === '' || trim($valueB) === '') {
            return ['ok' => false, 'error' => 'subject / 两个文档ID / 两个取值 均必填'];
        }
        self::ensureTables();
        $pdo = Database::pdo();
        $st = $pdo->prepare("INSERT OR IGNORE INTO kb_conflicts
            (subject, kb_doc_a, chunk_a, value_a, kb_doc_b, chunk_b, value_b, note)
            VALUES (?,?,0,?,?,0,?,?)");
        $st->execute([$subject, $docA, $valueA, $docB, $valueB, trim($note) . '（登记人：' . $user . '）']);
        return ['ok' => true, 'created' => $st->rowCount() > 0];
    }

    public static function list(string $status = 'open', int $limit = 100): array
    {
        self::ensureTables();
        $pdo = Database::pdo();
        $st = $pdo->prepare('SELECT * FROM kb_conflicts WHERE status=? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)));
        $st->execute([$status === '' ? 'open' : $status]);
        return ['ok' => true, 'conflicts' => $st->fetchAll(PDO::FETCH_ASSOC)];
    }

    /** 人工裁决：保留两值，只写采用口径与理由；不改写原值 */
    public static function resolve(int $id, string $decision, string $user): array
    {
        if (trim($decision) === '') { return ['ok' => false, 'error' => '裁决口径/理由必填']; }
        self::ensureTables();
        $pdo = Database::pdo();
        $st = $pdo->prepare("UPDATE kb_conflicts SET status='resolved', decision=?, decided_by=?, decided_at=datetime('now','localtime') WHERE id=? AND status='open'");
        $st->execute([$decision, $user, $id]);
        return ['ok' => $st->rowCount() > 0, 'id' => $id];
    }

    public static function stats(): array
    {
        self::ensureTables();
        $pdo = Database::pdo();
        $by = [];
        foreach ($pdo->query('SELECT status, COUNT(*) c FROM kb_conflicts GROUP BY status') as $r) { $by[(string) $r['status']] = (int) $r['c']; }
        return ['by_status' => $by, 'definition' => '并列暴露差异；不自动取一，最终口径由人裁决'];
    }
}
