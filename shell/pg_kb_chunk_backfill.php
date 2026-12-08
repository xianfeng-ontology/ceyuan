<?php
/**
 * pg_kb_chunk_backfill.php —— 在 PG 上重建 kb_chunk 切片（2026-12-08）
 * ────────────────────────────────────────────────────────────────────────
 * 为什么需要：SQLite 侧 kb_chunk 有 560 块，PG 侧为 0。切 PG 后知识库检索会"表在、内容空"。
 * 做法：**不搬运 SQLite 的行**，而是用与 shell/s1_kb_chunk_backfill.php 完全相同的
 *       切片算法，在 PG 的 kb_docs 上重算一遍 ⇒ 可复现、不依赖旧库、口径一致。
 *
 * 算法（与 S1 一致）：按行聚合到 400 字以上成块，最大 1200；标题行单独起块并记 section；
 *                    记录 char_start/char_end 以便回定位；sha256 为块文本摘要。
 *
 * 幂等：默认跳过已有块的文档；--rebuild 先清后切。
 * 用法：php shell/pg_kb_chunk_backfill.php [--rebuild] [--apply]
 */
declare(strict_types=1);

$root = str_replace('\\', '/', dirname(__DIR__));
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}
$apply   = isset($opts['apply']);
$rebuild = isset($opts['rebuild']);
$pgHost  = $opts['pg-host'] ?? '10.2.64.50';
$pgPort  = $opts['pg-port'] ?? '5432';
$pgDb    = $opts['pg-db'] ?? basename($root);
$pgUser  = $opts['pg-user'] ?? getenv('PGUSER');
$pgPass  = $opts['pg-pass'] ?? getenv('PGPASSWORD');
if (!$pgUser || !$pgPass) { fwrite(STDERR, "缺少 PG 凭据\n"); exit(2); }

$MIN = 400; $MAX = 1200;

$pg = new PDO("pgsql:host={$pgHost};port={$pgPort};dbname={$pgDb}", $pgUser, $pgPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 20]);

$docs = $pg->query("SELECT id, title, content FROM kb_docs WHERE COALESCE(content,'')<>'' ORDER BY id")->fetchAll();
echo "有正文的 kb_docs：" . count($docs) . " 份\n";
echo "模式：" . ($apply ? 'APPLY' : 'dry-run') . ($rebuild ? ' + rebuild' : '') . "\n";

$stat = ['docs' => 0, 'skipped' => 0, 'chunks' => 0, 'emptySection' => 0];

$insC = $pg->prepare("INSERT INTO kb_chunk (doc_id,seq,text,page_no,section,char_start,char_end,sha256,created_at)
                      VALUES (?,?,?,?,?,?,?,?,?)");
$cntQ = $pg->prepare("SELECT COUNT(*) FROM kb_chunk WHERE doc_id=?");
$delC = $pg->prepare("DELETE FROM kb_chunk WHERE doc_id=?");

$pg->beginTransaction();
try {
    foreach ($docs as $d) {
        $docId = (int) $d['id'];
        $cntQ->execute([$docId]);
        $exists = (int) $cntQ->fetchColumn();
        if ($exists > 0 && !$rebuild) { $stat['skipped']++; continue; }
        if ($exists > 0) { $delC->execute([$docId]); }

        $content = (string) $d['content'];
        if (mb_strlen($content) === 0) { continue; }

        $lines = preg_split('/\R/u', $content);
        $buf = ''; $bufStart = 0; $pos = 0; $seq = 0; $section = '';
        $docChunks = 0;

        $flush = function (string $text, int $start, int $end) use (&$seq, &$section, $docId, $insC, &$docChunks, &$stat) {
            $text = trim($text);
            if (mb_strlen($text) < 20) { return; }
            $seq++;
            $insC->execute([$docId, $seq, $text, null, $section, $start, $end, hash('sha256', $text), date('Y-m-d H:i:s')]);
            $docChunks++;
            $stat['chunks']++;
        };

        foreach ($lines as $line) {
            $lineLen = mb_strlen($line);
            if ($lineLen > 0 && $lineLen <= 40
                && preg_match('/^(#{1,6}\s|第[一二三四五六七八九十百]+[章节条]|[一二三四五六七八九十]+、|\d+[.、]\s?)/u', trim($line))) {
                if (mb_strlen(trim($buf)) >= 20) { $flush($buf, $bufStart, $pos); }
                $buf = '';
                $bufStart = $pos + $lineLen + 1;
                $section = trim(preg_replace('/^[#\s]+/u', '', $line));
                if ($section === '') { $stat['emptySection']++; }
                $pos += $lineLen + 1;
                continue;
            }
            if ($buf === '') { $bufStart = $pos; }
            $buf .= $line . "\n";
            if (mb_strlen($buf) >= $MIN) { $flush($buf, $bufStart, $pos + $lineLen); $buf = ''; $bufStart = $pos + $lineLen + 1; }
            $pos += $lineLen + 1;
            if (mb_strlen($buf) > $MAX) { $flush($buf, $bufStart, $pos); $buf = ''; $bufStart = $pos; }
        }
        if (mb_strlen(trim($buf)) >= 20) { $flush($buf, $bufStart, $pos); }
        $stat['docs']++;
    }

    if ($apply) { $pg->commit(); } else { $pg->rollBack(); }
} catch (Throwable $e) {
    if ($pg->inTransaction()) { $pg->rollBack(); }
    echo "❌ 已回滚: " . $e->getMessage() . "\n";
    exit(1);
}

printf("处理文档 %d / 跳过 %d / 生成块 %d / 空 section %d\n",
    $stat['docs'], $stat['skipped'], $stat['chunks'], $stat['emptySection']);

if ($apply) {
    $n = (int) $pg->query("SELECT COUNT(*) FROM kb_chunk")->fetchColumn();
    $withSec = (int) $pg->query("SELECT COUNT(*) FROM kb_chunk WHERE COALESCE(section,'')<>''")->fetchColumn();
    echo "PG kb_chunk 现有 {$n} 行（带 section {$withSec}）\n";
    try {
        $idx = $pg->query("EXPLAIN SELECT chunk_id FROM kb_chunk WHERE text ILIKE '%食品%' LIMIT 5")->fetchAll(PDO::FETCH_COLUMN);
        echo "索引命中检查:\n  " . implode("\n  ", array_slice($idx, 0, 3)) . "\n";
    } catch (Throwable $e) { /* 空表时 planner 可能不选索引，忽略 */ }
} else {
    echo "dry-run：未写库。确认后加 --apply。\n";
}
