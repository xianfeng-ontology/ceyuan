<?php
/**
 * 智味 · VectorService —— 向量检索服务（P4 深化 · 15 项差距补强）
 * 来源：参考 plmsys VectorService 设计，用 zhiwei ModelRouter::embed（模型池 embedding）+ kb_docs 实现
 * - embed(): 文本向量化（模型池 embedding 通道，失败降级 bigram）
 * - index(): 文档/知识入库向量化（kb_docs）
 * - search(): 语义检索 TOP N（余弦相似度；无向量时降级 KbService bigram）
 * - cosine(): 余弦相似度
 * 特性：AI 铁律只读；降级策略系统永远可跑
 */
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ModelRouter.php';
require_once __DIR__ . '/KbService.php';
/* 🔒 类存在守卫（2026-09-22 掘其用 · 方案 B2）：让本文件【幂等加载】
   —— 无论被 require / require_once、从何处加载，重复加载都不再触发
      `Fatal error: Cannot redeclare class VectorService`（平台级治本）。 */
if (class_exists('VectorService', false)) { return; }


class VectorService
{
    private const DIM = 512; // 降级向量维度（无 embedding 模型时用哈希向量）

    /** 本次 embed() 实际使用的通道：vector / hash / null（未调用） */
    private static ?string $lastEmbedMethod = null;

    /** 取 embedding 模型（模型池 mtype=embedding 且 passed/enabled、last_ok 优先）
     *  2026-11-30 修复：列名 type → mtype（model_pool 实际列），并补 status 过滤，
     *  与 ModelRouter::route() 口径一致；此前恒返回 null，导致永远走哈希降级。 */
    private static function embedModel(): ?array
    {
        try {
            $pdo = Database::pdo();
            $r = $pdo->query("SELECT * FROM model_pool WHERE mtype='embedding' AND enabled=1 AND status='passed' ORDER BY (last_ok IS NOT NULL AND last_ok!='') DESC, last_ok DESC, id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            return $r ?: null;
        } catch (Throwable $e) { return null; }
    }

    /** LLM 出域闸门（老路四硬门槛之一）：
     *  外部 embedding 端点默认不发业务文档；仅本地/内网端点自动放行。
     *  云端端点须显式设置环境变量 CEYUAN_EMBED_OUTBOUND=1 才启用真向量。 */
    private static function outboundAllowed(array $m): bool
    {
        $url = strtolower(trim((string) ($m['base_url'] ?? '')));
        if ($url === '') { return false; }
        if (preg_match('#^https?://(127\.0\.0\.1|localhost|10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)#', $url)) {
            return true;
        }
        return getenv('CEYUAN_EMBED_OUTBOUND') === '1';
    }

    /** 向量化：模型池 embedding 优先，失败降级哈希向量（系统永远可跑） */
    public static function embed(string $text): array
    {
        $text = trim($text);
        self::$lastEmbedMethod = null;
        if ($text === '') { return []; }
        $m = self::embedModel();
        if ($m && !self::outboundAllowed($m)) {
            // 模型可用但出域未授权：明确走本地哈希，不静默外发业务内容
            static $warned = false;
            if (!$warned) { error_log('[VectorService] OUTBOUND_BLOCKED: embedding endpoint not local; use CEYUAN_EMBED_OUTBOUND=1 to authorize'); $warned = true; }
            $m = null;
        }
        if ($m) {
            try {
                $v = ModelRouter::embed($m, $text);
                if (is_array($v) && count($v) > 0) {
                    self::$lastEmbedMethod = 'vector';
                    return $v;
                }
            } catch (Throwable $e) { /* 降级 */ }
        }
        // 降级：哈希向量（bigram 特征，512 维）——必须与真向量区分标注
        self::$lastEmbedMethod = 'hash';
        return self::hashVector($text);
    }

    /** 本次 embed 实际通道（供检索结果诚实标注） */
    public static function lastEmbedMethod(): string
    {
        return self::$lastEmbedMethod ?? 'none';
    }

    /** 降级哈希向量（bigram 特征哈希，确定性） */
    private static function hashVector(string $text): array
    {
        $v = array_fill(0, self::DIM, 0.0);
        $grams = [];
        $len = mb_strlen($text, 'UTF-8');
        for ($i = 0; $i < $len - 1; $i++) { $grams[] = mb_substr($text, $i, 2, 'UTF-8'); }
        foreach ($grams as $g) {
            $h = crc32($g);
            $idx = $h % self::DIM;
            $v[$idx] += 1.0;
        }
        $norm = sqrt(array_sum(array_map(fn($x) => $x * $x, $v))) ?: 1;
        foreach ($v as $k => $x) { $v[$k] = $x / $norm; }
        return $v;
    }

    /** 余弦相似度 */
    public static function cosine(array $a, array $b): float
    {
        if (!$a || !$b || count($a) !== count($b)) { return 0.0; }
        $dot = 0.0; $na = 0.0; $nb = 0.0;
        foreach ($a as $i => $x) {
            $dot += $x * $b[$i];
            $na += $x * $x;
            $nb += $b[$i] * $b[$i];
        }
        return $na && $nb ? $dot / (sqrt($na) * sqrt($nb)) : 0.0;
    }

    /** 文档入库（kb_docs 向量化：内容切块 → 每块向量 → 存 kb_docs.v_embed）
     *  2026-11-30 P2-⑦：块级指纹复用，未变更块不重算；检查点记录已处理的内容指纹。 */
    public static function index(int $docId, bool $force = false): array
    {
        try {
            self::ensureEmbeddingColumn();
            KbIncrementService::ensureSchema();
            $pdo = Database::pdo();
            $st = $pdo->prepare('SELECT * FROM kb_docs WHERE id=?');
            $st->execute([$docId]);
            $doc = $st->fetch(PDO::FETCH_ASSOC);
            if (!$doc) { return ['ok' => false, 'error' => '文档不存在']; }
            $content = (string) ($doc['content'] ?? '');
            if ($content === '') { return ['ok' => false, 'error' => '文档内容为空']; }
            $hash = KbIncrementService::hash((string) $doc['title'], $content);
            $oldVecs = json_decode((string) ($doc['v_embed'] ?? ''), true) ?: [];
            if (!$force && !KbIncrementService::needVector($doc)) {
                return ['ok' => true, 'skipped' => true, 'chunks' => count($oldVecs),
                    'dim' => count((array) ($oldVecs[0]['v'] ?? [])), 'content_hash' => $hash, 'embed_method' => 'reuse'];
            }
            // 分块（~500 字/块）
            $chunks = [];
            $len = mb_strlen($content, 'UTF-8');
            $step = 500;
            for ($i = 0; $i < $len; $i += $step) {
                $chunks[] = mb_substr($content, $i, $step, 'UTF-8');
            }
            if (!$chunks) { $chunks = [$content]; }
            $vectors = []; $reused = 0;
            foreach ($chunks as $ci => $ck) {
                $h = hash('sha256', $ck);
                if (!$force && isset($oldVecs[$ci]['h']) && $oldVecs[$ci]['h'] === $h && is_array($oldVecs[$ci]['v'] ?? null)) {
                    $vectors[] = $oldVecs[$ci]; // 块未变 → 复用旧向量
                    $reused++;
                } else {
                    $vectors[] = ['h' => $h, 'chunk' => $ck, 'v' => self::embed($ck)];
                }
            }
            $pdo->prepare('UPDATE kb_docs SET v_embed=?, content_hash=? WHERE id=?')
                ->execute([json_encode($vectors, JSON_UNESCAPED_UNICODE), $hash, $docId]);
            KbIncrementService::markVector($docId, $hash, count($chunks));
            return ['ok' => true, 'chunks' => count($chunks), 'dim' => count($vectors[0]['v'] ?? []),
                'reused' => $reused, 'embed_method' => $reused === count($chunks) ? 'reuse' : self::lastEmbedMethod(),
                'content_hash' => $hash];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** 确保 kb_docs.v_embed 列存在（幂等；index() 与批量索引共用） */
    private static function ensureEmbeddingColumn(): void
    {
        $pdo = Database::pdo();
        $hasCol = (int) $pdo->query("SELECT COUNT(*) FROM pragma_table_info('kb_docs') WHERE name='v_embed'")->fetchColumn();
        if ($hasCol === 0) {
            $pdo->exec("ALTER TABLE kb_docs ADD COLUMN v_embed TEXT DEFAULT ''");
        }
    }

    /** 批量补索引：默认只处理尚未索引的文档；force=true 全量重建（内容变更后用）
     *  2026-11-30 新增：此前 index() 仅有手动单条入口，v_embed 从未生成。 */
    public static function indexPending(int $limit = 50, bool $force = false): array
    {
        $t0 = microtime(true);
        try {
            self::ensureEmbeddingColumn();
            KbIncrementService::ensureSchema();
            $pdo = Database::pdo();
            $n = max(1, min(200, $limit));
            /* ⑦：按检查点判断「内容变更或从未索引」，不再只看 v_embed 是否为空。 */
            $where = $force ? '' : ' WHERE cp.kb_doc_id IS NULL OR cp.vector_hash <> d.content_hash'
                . " OR d.v_embed IS NULL OR d.v_embed=''";
            $rows = $pdo->query("SELECT d.id FROM kb_docs d LEFT JOIN kb_index_checkpoint cp ON cp.kb_doc_id=d.id{$where} ORDER BY d.id LIMIT {$n}")
                ->fetchAll(PDO::FETCH_ASSOC);
            $ok = 0; $skipped = 0; $failed = [];
            foreach ($rows as $r) {
                $id = (int) $r['id'];
                $res = self::index($id, $force);
                if (!empty($res['ok'])) { $ok++; if (!empty($res['skipped'])) { $skipped++; } }
                else { $failed[] = ['id' => $id, 'error' => (string) ($res['error'] ?? '')]; }
            }
            return ['ok' => true, 'scanned' => count($rows), 'indexed' => $ok, 'skipped' => $skipped,
                'failed' => $failed, 'embed_method' => self::lastEmbedMethod(),
                'elapsed' => round(microtime(true) - $t0, 2)];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /** 检查点总览（管理页/验收回测用） */
    public static function checkpointStats(): array
    {
        return KbIncrementService::stats();
    }

    /** 降级留痕：只记录降级事件，不污染正常检索的 q_key/re_asked 统计 */
    private static function logDegradation(string $query, string $method, string $reason): void
    {
        try {
            $pdo = Database::pdo();
            $pdo->prepare('INSERT INTO kb_query_log (question, q_key, asked_by, matched_doc, hit, re_asked, at) VALUES (?,?,?,?,?,?,datetime("now","localtime"))')
                ->execute([mb_substr($query, 0, 120, 'UTF-8'), 'degrade:' . $method, 'vector:search', 0, 0, 0]);
        } catch (Throwable $e) { /* 日志失败不影响检索 */ }
        error_log('[VectorService] degradation to ' . $method . ': ' . mb_substr($reason, 0, 200, 'UTF-8'));
    }

    /** 语义检索：查询向量 vs 文档块向量 → TOP N（降级 KbService bigram） */
    public static function search(string $query, int $top = 5): array
    {
        $q = trim($query);
        if ($q === '') { return ['ok' => false, 'rows' => [], 'error' => '查询为空']; }
        $qv = self::embed($q);
        try {
            $pdo = Database::pdo();
            $docs = $pdo->query("SELECT id, dtype, source, biz_id, title, content, v_embed FROM kb_docs WHERE v_embed != '' AND v_embed IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC);
            $hits = [];
            foreach ($docs as $d) {
                $vecs = json_decode((string) $d['v_embed'], true) ?: [];
                $best = 0.0; $bestChunk = '';
                foreach ($vecs as $ck) {
                    $sim = self::cosine($qv, (array) ($ck['v'] ?? []));
                    if ($sim > $best) { $best = $sim; $bestChunk = (string) ($ck['chunk'] ?? ''); }
                }
                if ($best > 0.05) {
                    $hits[] = [
                        'id' => (int) $d['id'], 'dtype' => (string) $d['dtype'],
                        'title' => (string) $d['title'], 'score' => round($best, 4),
                        'snippet' => mb_substr($bestChunk !== '' ? $bestChunk : (string) $d['content'], 0, 120, 'UTF-8'),
                    ];
                }
            }
            usort($hits, fn($a, $b) => $b['score'] <=> $a['score']);
            $hits = array_slice($hits, 0, $top);
            // 2026-11-30：按实际通道标注，不再无条件写 'vector'
            return ['ok' => true, 'rows' => $hits, 'count' => count($hits), 'method' => self::lastEmbedMethod()];
        } catch (Throwable $e) {
            // 降级：KbService bigram（真降级才标记 degraded，并留痕）
            try {
                $rows = KbService::search($q, $top);
                self::logDegradation($q, 'bigram', $e->getMessage());
                return ['ok' => true, 'rows' => $rows, 'count' => count($rows),
                    'method' => 'bigram', 'degraded' => true, 'degraded_reason' => $e->getMessage()];
            } catch (Throwable $e2) {
                return ['ok' => false, 'rows' => [], 'error' => $e2->getMessage()];
            }
        }
    }
}
