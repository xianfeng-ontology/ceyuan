<?php
/**
 * 📦 ODS 落地摘要（T3 · 2026-12-01 掘其用）
 * ------------------------------------------------------------------
 * 定位：`ods_landing` 的**第一个运行期只读消费方**。
 *   现状（改前实测）：该表 24,944 行 / 275 源表 / 1 批，但 `grep -rn "ods_landing" WWW/ceyuan --include=*.php`
 *   只命中 `shell/` 下的迁移脚本（非运行时）—— 数据落了地，运行期零消费 ⇒ AI 吃的仍是示例数据。
 *   本端点把「这批数据什么时候进的、多少源表、每张表多少行、批内是否自洽」变成可被页面/AI
 *   直接取用的形状（一次 SELECT 聚合，不复制数据、不建缓存表）。
 *
 * 口径：
 *   · **只读**：全部 SQL 为 SELECT，无 INSERT/UPDATE/DELETE/CREATE；
 *   · **GET 无副作用**：无埋点、无自动建磁贴、无写审计；
 *   · **100% prepared statement**：含 LIMIT 也走参数绑定（不拼字符串）。
 *
 * 鉴权：平台会话 + `isAdmin()`（复用 index.php L157 既有判定，不新造）。
 *   理由同「数据中心」BD03（/dbadmin）：源表名 + 行数属系统元数据，仅管理员可见；
 *   非管理员返回 `ok:false / DENY`（与既有接口同一错误信封）。
 *
 * 返回形状（对账口径写在响应里，前端/验收可自证）：
 *   {ok, generated_at,
 *    totals:{rows,tables,batches,lineage_tables,empty_tables,ok_tables},
 *    recent:{last_landed_at,first_landed_at,src_engine,batch_id},
 *    by_source:[{source_table,rows}...],      // 按行数降序，默认 top20（?limit=1..50 可调）
 *    sample_batch:{batch_id,src_engine,rows,tables,landed_at,last_landed_at,lineage_status},
 *    reconcile:{lineage_src_rows,lineage_ods_rows,delta_rows}}
 *
 * 数据源分工（**别再混算**）：
 *   · `ods_landing`  —— 只统计**真有行**的源表（275）；
 *   · `data_ingest_lineage` —— 每源表一条（含 0 行的空表，共 349 条，status 全 ok）。
 *   ⇒ totals.tables=275（落地有行） / totals.lineage_tables=349（登记源表） / empty_tables=74。
 *   ⚠️ 2026-12-01 更正：任务书里"349 批"实为**349 条源表登记**，不是批次数；实测批次 = 1。
 *
 * 证伪方式：① `php -l` 语法；② 端点返回三数与直查 SQL 逐一对账
 *   （SELECT COUNT(*), COUNT(DISTINCT src_table), COUNT(DISTINCT batch_id) FROM ods_landing）；
 *   ③ 只读校验：改后 `ods_landing` 行数/`MAX(id)` 不变；④ gate_check --fast exit=0。
 */
require_once __DIR__ . '/../core/Database.php';

if ($path === '/api/ods/summary' && $method === 'GET') {
    $me = currentUser();
    if (!$me) {
        json_out(['ok' => false, 'error' => ['code' => 'NOAUTH', 'message' => '未登录']]);
    }
    if (!isAdmin($me)) {
        json_out(['ok' => false, 'error' => ['code' => 'DENY', 'message' => '仅系统管理员可查看 ODS 落地摘要']]);
    }

    $pdo = Database::pdo();
    /* top-N 条数：默认 20，夹在 1..500（仍走绑定参数，不拼 SQL）。
       `?limit=500` ≥ 当前源表数 275 ⇒ 即"每张表多少行"的全量口径（275 行 JSON ≈ 9KB）。 */
    $limit = max(1, min(500, (int) ($_GET['limit'] ?? 20)));

    try {
        /* ① 总量（明细表口径 = 真有行的源表） */
        $st = $pdo->prepare('SELECT COUNT(*) AS rows, COUNT(DISTINCT src_table) AS tables, COUNT(DISTINCT batch_id) AS batches FROM ods_landing');
        $st->execute();
        $tot = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        /* ② 落地时间：最近一次 / 最早一次 */
        $st = $pdo->prepare('SELECT MAX(collect_at) AS last_landed_at, MIN(collect_at) AS first_landed_at FROM ods_landing');
        $st->execute();
        $tspan = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        /* ③ 当前引擎（单源 plm；多源落地后会自然多于一行，故取 GROUP_CONCAT 形态） */
        $st = $pdo->prepare('SELECT src_engine, COUNT(*) AS rows FROM ods_landing GROUP BY src_engine ORDER BY rows DESC');
        $st->execute();
        $engines = $st->fetchAll(PDO::FETCH_ASSOC);

        /* ④ 每源表行数（top-N，按行数降序；同数按表名稳定排序） */
        $st = $pdo->prepare('SELECT src_table, COUNT(*) AS rows FROM ods_landing GROUP BY src_table ORDER BY rows DESC, src_table ASC LIMIT ?');
        $st->bindValue(1, $limit, PDO::PARAM_INT);
        $st->execute();
        $bySource = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $bySource[] = ['source_table' => (string) $r['src_table'], 'rows' => (int) $r['rows']];
        }

        /* ⑤ 批次样本（取最近落地的一批：行数/源表数/落地时点） */
        $st = $pdo->prepare('SELECT batch_id, src_engine, COUNT(*) AS rows, COUNT(DISTINCT src_table) AS tables,
                                    MIN(collect_at) AS landed_at, MAX(collect_at) AS last_landed_at
                               FROM ods_landing
                              GROUP BY batch_id, src_engine
                              ORDER BY last_landed_at DESC
                              LIMIT 1');
        $st->execute();
        $batch = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        /* ⑥ 血缘登记（每源表一条，含空表；用于回答"登记了多少源表 + 是否全 ok + 行数是否对得上"） */
        $st = $pdo->prepare("SELECT COUNT(*) AS tables,
                                    SUM(CASE WHEN src_rows > 0 THEN 1 ELSE 0 END) AS tables_with_rows,
                                    SUM(CASE WHEN src_rows = 0 THEN 1 ELSE 0 END) AS empty_tables,
                                    SUM(CASE WHEN status = 'ok' THEN 1 ELSE 0 END) AS ok_tables,
                                    COALESCE(SUM(src_rows), 0) AS src_rows,
                                    COALESCE(SUM(ods_rows), 0) AS ods_rows
                               FROM data_ingest_lineage");
        $st->execute();
        $lin = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        $rows    = (int) ($tot['rows'] ?? 0);
        $tables  = (int) ($tot['tables'] ?? 0);
        $batches = (int) ($tot['batches'] ?? 0);
        $linSrc  = (int) ($lin['src_rows'] ?? 0);
        $linOds  = (int) ($lin['ods_rows'] ?? 0);
        $status  = ((int) ($lin['ok_tables'] ?? 0) === (int) ($lin['tables'] ?? 0) && (int) ($lin['tables'] ?? 0) > 0) ? 'ok' : 'warn';

        json_out([
            'ok' => true,
            'generated_at' => date('c'),
            'totals' => [
                'rows' => $rows,
                'tables' => $tables,
                'batches' => $batches,
                'lineage_tables' => (int) ($lin['tables'] ?? 0),
                'empty_tables' => (int) ($lin['empty_tables'] ?? 0),
                'ok_tables' => (int) ($lin['ok_tables'] ?? 0),
            ],
            'recent' => [
                'last_landed_at' => $tspan['last_landed_at'] ?? null,
                'first_landed_at' => $tspan['first_landed_at'] ?? null,
                'src_engine' => $engines[0]['src_engine'] ?? null,
                'batch_id' => $batch['batch_id'] ?? null,
            ],
            'by_source' => $bySource,
            'sample_batch' => [
                'batch_id' => $batch['batch_id'] ?? null,
                'src_engine' => $batch['src_engine'] ?? null,
                'rows' => (int) ($batch['rows'] ?? 0),
                'tables' => (int) ($batch['tables'] ?? 0),
                'landed_at' => $batch['landed_at'] ?? null,
                'last_landed_at' => $batch['last_landed_at'] ?? null,
                'lineage_status' => $status,
            ],
            'reconcile' => [
                'lineage_src_rows' => $linSrc,
                'lineage_ods_rows' => $linOds,
                'delta_rows' => $linOds - $rows,
            ],
        ]);
    } catch (Throwable $e) {
        json_out(['ok' => false, 'error' => ['code' => 'ERR', 'message' => 'ODS 摘要查询失败：' . $e->getMessage()]]);
    }
}
