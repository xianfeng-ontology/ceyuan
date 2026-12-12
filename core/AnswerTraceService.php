<?php
/* ═══════════════════════════════════════════════════════════════════════
 * 🧾 AnswerTraceService · 回答证据链（2026-12-10）
 * ============================================================================
 * 依据：外部《企业级可信问数的工程闭环》——「工具调用参数、使用的语义定义、生成 SQL 和
 *   执行结果一并记录，后续才有条件还原答案是怎么得出的」。
 * 我方实测缺口：`term_usage` 只记"问了什么术语"、`ai_usage` 只记"调了哪个模型"，
 *   **两者不串** ⇒ 拿任意一条历史回答，无法还原"哪版术语 → 哪条 SQL → 什么条件 → 什么结果"。
 * 设计：一张表 + 一个服务 + 三个接入点（问数 / 术语取数 / 指标计算）。
 *   不存全量结果（防膨胀），存 digest + 前 500 字摘要 —— 足以定位与比对，细节回原始来源查。
 * 铁律：记录失败绝不阻塞业务（fail-open），但留 error_log；只增不改（审计语义）。
 * ═══════════════════════════════════════════════════════════════════════ */
require_once __DIR__ . '/Database.php';

class AnswerTraceService
{
    private static bool $ready = false;

    public static function ensureSchema(): void
    {
        if (self::$ready) { return; }
        $pdo = Database::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS answer_trace (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            question   TEXT NOT NULL DEFAULT '',
            source     TEXT NOT NULL DEFAULT '',   -- ask | term | metric | mcp
            terms_json TEXT NOT NULL DEFAULT '[]', -- [{key,version,status}]
            metric_code TEXT NOT NULL DEFAULT '',
            sql_text   TEXT NOT NULL DEFAULT '',
            params_json TEXT NOT NULL DEFAULT '{}',
            row_state  TEXT NOT NULL DEFAULT '',   -- data | empty | error
            result_digest TEXT NOT NULL DEFAULT '',
            result_brief  TEXT NOT NULL DEFAULT '',
            row_count  INTEGER NOT NULL DEFAULT 0,
            latency_ms INTEGER NOT NULL DEFAULT 0,
            user       TEXT NOT NULL DEFAULT '',
            error      TEXT NOT NULL DEFAULT '',
            at         TEXT NOT NULL DEFAULT ''
        )");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_at_q ON answer_trace(question)");
        $pdo->exec("CREATE INDEX IF NOT EXISTS idx_at_at ON answer_trace(at)");
        self::$ready = true;
    }

    /**
     * 记一条证据链。
     * @param array $d question/source/terms/metric_code/sql/params/row_state/rows/latency_ms/user/error
     */
    public static function record(array $d): int
    {
        try {
            self::ensureSchema();
            $rows = (array) ($d['rows'] ?? []);
            $brief = '';
            if ($rows) { $brief = mb_substr(json_encode($rows, JSON_UNESCAPED_UNICODE) ?: '', 0, 500); }
            $digest = $rows ? substr(hash('sha256', json_encode($rows, JSON_UNESCAPED_UNICODE) ?: ''), 0, 16) : '';
            $pdo = Database::pdo();
            $pdo->prepare("INSERT INTO answer_trace
                (question, source, terms_json, metric_code, sql_text, params_json, row_state,
                 result_digest, result_brief, row_count, latency_ms, user, error, at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)")
                ->execute([
                    mb_substr(trim((string) ($d['question'] ?? '')), 0, 300),
                    (string) ($d['source'] ?? ''),
                    json_encode((array) ($d['terms'] ?? []), JSON_UNESCAPED_UNICODE),
                    (string) ($d['metric_code'] ?? ''),
                    mb_substr((string) ($d['sql'] ?? ''), 0, 2000),
                    json_encode((array) ($d['params'] ?? []), JSON_UNESCAPED_UNICODE),
                    (string) ($d['row_state'] ?? ''),
                    $digest, $brief, count($rows),
                    (int) ($d['latency_ms'] ?? 0),
                    (string) ($d['user'] ?? ($_SESSION['portal_user']['username'] ?? '')),
                    mb_substr((string) ($d['error'] ?? ''), 0, 300),
                    date('Y-m-d H:i:s'),
                ]);
            return (int) $pdo->lastInsertId();
        } catch (Throwable $e) {
            error_log('[AnswerTrace] 记录失败（不影响回答）：' . $e->getMessage());
            return 0;
        }
    }

    /** 取一条完整证据链（还原"这个数字怎么来的"） */
    public static function get(int $id): ?array
    {
        self::ensureSchema();
        $st = Database::pdo()->prepare('SELECT * FROM answer_trace WHERE id=?');
        $st->execute([$id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return null; }
        $r['terms'] = json_decode((string) $r['terms_json'], true) ?: [];
        $r['params'] = json_decode((string) $r['params_json'], true) ?: [];
        return $r;
    }

    /** 最近记录（列表） */
    public static function recent(int $limit = 20, string $source = ''): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $sql = 'SELECT id, question, source, metric_code, row_state, row_count, latency_ms, user, at, error FROM answer_trace';
        $args = [];
        if ($source !== '') { $sql .= ' WHERE source=?'; $args[] = $source; }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(200, $limit));
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * ③ 变更影响分析：某术语被哪些历史回答用过（改术语前先看下游）
     * 依据：文章「变更要做依赖影响分析，改一个术语前先看下游」。
     */
    public static function impactByTerm(string $termKey, int $limit = 50): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, question, source, at, row_state FROM answer_trace
                             WHERE terms_json LIKE ? ORDER BY id DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute(['%"' . $termKey . '"%']);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return ['term' => $termKey, 'affected' => count($rows), 'rows' => $rows];
    }

    /** ③ 变更影响分析：某指标被哪些历史回答用过 */
    public static function impactByMetric(string $metricCode, int $limit = 50): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $st = $pdo->prepare("SELECT id, question, source, at, row_state FROM answer_trace
                             WHERE metric_code=? ORDER BY id DESC LIMIT " . max(1, min(500, $limit)));
        $st->execute([$metricCode]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        return ['metric' => $metricCode, 'affected' => count($rows), 'rows' => $rows];
    }

    /** 台账统计 */
    public static function stats(): array
    {
        self::ensureSchema();
        $pdo = Database::pdo();
        $by = [];
        foreach ($pdo->query("SELECT source, COUNT(*) c FROM answer_trace GROUP BY source") as $r) { $by[$r['source']] = (int) $r['c']; }
        return [
            'total' => (int) $pdo->query("SELECT COUNT(*) FROM answer_trace")->fetchColumn(),
            'by_source' => $by,
            'with_terms' => (int) $pdo->query("SELECT COUNT(*) FROM answer_trace WHERE terms_json<>'[]'")->fetchColumn(),
            'error_rows' => (int) $pdo->query("SELECT COUNT(*) FROM answer_trace WHERE row_state='error'")->fetchColumn(),
        ];
    }
}
