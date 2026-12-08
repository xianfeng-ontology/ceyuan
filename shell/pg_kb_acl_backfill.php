<?php
/**
 * pg_kb_acl_backfill.php —— 把 kb_acl（文档可见性）从 SQLite 搬到 PG（2026-12-08）
 * ────────────────────────────────────────────────────────────────────────
 * 为什么需要：AiScopeService::canSee() 是 fail-closed —— **无 ACL 记录 ⇒ 不可见**。
 *             PG 侧 kb_acl 为 0 行时，即使 kb_chunk 已补齐，检索也全部被拦
 *             （实测：mode=trgm / count=0 / blocked=3）。
 *
 * 与 chunk 的区别：kb_acl 是**权限配置**而非派生数据，直接搬行即可（不重算）。
 * 幂等：按 doc_id 覆盖（ON CONFLICT DO UPDATE）。默认 dry-run。
 *
 * 用法：php shell/pg_kb_acl_backfill.php --pg-user=… --pg-pass=… [--apply]
 */
declare(strict_types=1);

$root = str_replace('\\', '/', dirname(__DIR__));
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}
$apply  = isset($opts['apply']);
$sqlite = $opts['sqlite'] ?? ($root . '/data/' . basename($root) . '.db');
$pgUser = $opts['pg-user'] ?? getenv('PGUSER');
$pgPass = $opts['pg-pass'] ?? getenv('PGPASSWORD');
$pgDb   = $opts['pg-db'] ?? basename($root);
if (!$pgUser || !$pgPass) { fwrite(STDERR, "缺少 PG 凭据\n"); exit(2); }

$sl = new PDO('sqlite:' . $sqlite, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pg = new PDO("pgsql:host=10.2.64.50;port=5432;dbname={$pgDb}", $pgUser, $pgPass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 20]);

$slCols = $sl->query("select name from pragma_table_info('kb_acl')")->fetchAll(PDO::FETCH_COLUMN);
$pgCols = $pg->query("select column_name from information_schema.columns where table_schema='public' and table_name='kb_acl' order by ordinal_position")->fetchAll(PDO::FETCH_COLUMN);
$cols = array_values(array_intersect($slCols, $pgCols));
echo "SQLite 列: " . implode(',', $slCols) . "\n";
echo "PG 列    : " . implode(',', $pgCols) . "\n";
echo "取交集   : " . implode(',', $cols) . "\n";

$rows = $sl->query("select * from kb_acl")->fetchAll();
$pgCnt = (int) $pg->query("select count(*) from kb_acl")->fetchColumn();
printf("SQLite 行数=%d / PG 现有=%d / 模式=%s\n", count($rows), $pgCnt, $apply ? 'APPLY' : 'dry-run');
if (!$rows) { echo "无数据可搬\n"; exit(0); }

$q = implode(',', array_map(fn($c) => '"' . $c . '"', $cols));
$ph = implode(',', array_fill(0, count($cols), '?'));
$sets = implode(', ', array_map(fn($c) => '"' . $c . '"=EXCLUDED."' . $c . '"', array_values(array_diff($cols, ['doc_id']))));
$sql = "INSERT INTO kb_acl ({$q}) VALUES ({$ph}) ON CONFLICT (doc_id) DO UPDATE SET {$sets}";

if (!$apply) {
    echo "首行样例: " . json_encode($rows[0], JSON_UNESCAPED_UNICODE) . "\n";
    echo "dry-run：未写库。确认后加 --apply。\n";
    exit(0);
}

$pg->beginTransaction();
try {
    $st = $pg->prepare($sql);
    foreach ($rows as $r) {
        $st->execute(array_map(fn($c) => $r[$c], $cols));
    }
    $pg->commit();
} catch (Throwable $e) {
    if ($pg->inTransaction()) { $pg->rollBack(); }
    echo "❌ 已回滚: " . $e->getMessage() . "\n";
    exit(1);
}

$n = (int) $pg->query("select count(*) from kb_acl")->fetchColumn();
$vis = $pg->query("select visibility, count(*) c from kb_acl group by 1 order by 2 desc")->fetchAll();
echo "✅ PG kb_acl 现有 {$n} 行\n";
foreach ($vis as $v) { echo "   {$v['visibility']}: {$v['c']}\n"; }
