<?php
/**
 * TaskQueue —— 调度执行域的数据访问（sched_*）
 * ────────────────────────────────────────────────────────────────────────
 * ⚠ 与 TaskService（task_*，业务工单流转）是两套东西，不可混用。
 *
 * 约定：
 *   · 时间一律 "Y-m-d H:i:s"（TEXT），跨 SQLite/PG 一致
 *   · 派发幂等：UNIQUE(def_id, scheduled_at, attempt)，重复插入直接忽略
 *   · 认领原子：UPDATE ... WHERE id=? AND status='queued'，受影响行数=1 才算抢到
 *   · 所有写操作走 Database::pdo()（PG 下自动经 PgsqlCompat 改写）
 */
if (class_exists('TaskQueue', false)) { return; }

final class TaskQueue
{
    public const STATUS_QUEUED  = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_SUCCESS = 'success';
    public const STATUS_FAILED  = 'failed';
    public const STATUS_TIMEOUT = 'timeout';
    public const STATUS_KILLED  = 'killed';
    public const STATUS_DEAD    = 'dead';

    private static function pdo(): PDO { return Database::pdo(); }
    private static function now(): string { return date('Y-m-d H:i:s'); }

    /* ───────────── 定义 ───────────── */

    /** 到期任务（enabled=1 且 next_run_at <= 现在），按到期时间升序 */
    public static function dueDefs(int $limit = 50): array
    {
        $st = self::pdo()->prepare(
            'SELECT * FROM sched_def WHERE enabled=1 AND next_run_at IS NOT NULL AND next_run_at <= ? '
            . 'ORDER BY next_run_at ASC LIMIT ' . max(1, min(500, $limit))
        );
        $st->execute([self::now()]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function defByCode(string $code): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM sched_def WHERE code = ? LIMIT 1');
        $st->execute([$code]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /** 推进定义的 next_run_at；顺带记录 last_run_at */
    public static function advance(int $defId, ?string $nextRunAt, ?string $lastRunAt = null): void
    {
        $st = self::pdo()->prepare('UPDATE sched_def SET next_run_at=?, last_run_at=COALESCE(?, last_run_at), updated_at=? WHERE id=?');
        $st->execute([$nextRunAt, $lastRunAt, self::now(), $defId]);
    }

    /* ───────────── 运行实例 ───────────── */

    /**
     * 幂等入队：同一 (def_id, scheduled_at, attempt) 只会有一行。
     * @return int|null 新行 id；已存在则返回 null
     */
    public static function enqueue(array $def, string $scheduledAt, int $attempt = 1): ?int
    {
        $id = null;
        self::writeRetry(function () use ($def, $scheduledAt, $attempt, &$id) {
            $pdo = self::pdo();
            try {
                $st = $pdo->prepare('INSERT INTO sched_run (def_id, code, scheduled_at, attempt, status, created_at) VALUES (?,?,?,?,?,?)');
                $st->execute([(int) $def['id'], (string) $def['code'], $scheduledAt, $attempt, self::STATUS_QUEUED, self::now()]);
                $id = (int) $pdo->lastInsertId();
            } catch (Throwable $e) {
                $m = strtolower($e->getMessage());
                if (strpos($m, 'unique') !== false || strpos($m, 'duplicate') !== false) { $id = null; return; }  // 幂等命中
                throw $e;
            }
        }, 6, 'enqueue:' . (string) ($def['code'] ?? ''));
        return $id;
    }

    /** 原子认领：只有 status=queued 才能被抢到 */
    public static function claim(int $runId, string $worker, int $leaseSec): bool
    {
        $ok = false;
        self::writeRetry(function () use ($runId, $worker, $leaseSec, &$ok) {
            $now = self::now();
            $st = self::pdo()->prepare(
                'UPDATE sched_run SET status=?, worker=?, lease_until=?, heartbeat_at=?, started_at=COALESCE(started_at, ?) '
                . 'WHERE id=? AND status=?'
            );
            $st->execute([
                self::STATUS_RUNNING, $worker,
                date('Y-m-d H:i:s', time() + max(30, $leaseSec)),
                $now, $now, $runId, self::STATUS_QUEUED,
            ]);
            $ok = $st->rowCount() === 1;
        });
        return $ok;
    }

    public static function heartbeat(int $runId, int $leaseSec): void
    {
        $now = self::now();
        $st = self::pdo()->prepare('UPDATE sched_run SET heartbeat_at=?, lease_until=? WHERE id=?');
        $st->execute([$now, date('Y-m-d H:i:s', time() + max(30, $leaseSec)), $runId]);
    }

    /** 结束一次运行 */
    /** 结束一次运行（记账类：锁冲突时重试，不杀调度器） */
    public static function finish(int $runId, string $status, ?int $exitCode, int $durationMs, string $error = '', string $outputPath = ''): void
    {
        self::writeRetry(function () use ($runId, $status, $exitCode, $durationMs, $error, $outputPath) {
            $st = self::pdo()->prepare(
                'UPDATE sched_run SET status=?, exit_code=?, duration_ms=?, error=?, output_path=?, finished_at=?, lease_until=NULL WHERE id=?'
            );
            $st->execute([$status, $exitCode, $durationMs, mb_substr($error, 0, 2000), $outputPath, self::now(), $runId]);
        }, 8, 'finish:' . $status . ':run' . $runId);
    }

    /** 队列中的待执行实例（最早创建优先） */
    public static function queuedRuns(int $limit = 20): array
    {
        $st = self::pdo()->prepare('SELECT * FROM sched_run WHERE status=? ORDER BY created_at ASC, id ASC LIMIT ' . max(1, min(200, $limit)));
        $st->execute([self::STATUS_QUEUED]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** 租约过期但仍在 running 的实例（worker 失联 / 进程被杀） */
    public static function stuckRuns(int $limit = 50): array
    {
        $st = self::pdo()->prepare(
            'SELECT * FROM sched_run WHERE status=? AND lease_until IS NOT NULL AND lease_until < ? '
            . 'ORDER BY lease_until ASC LIMIT ' . max(1, min(200, $limit))
        );
        $st->execute([self::STATUS_RUNNING, self::now()]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function defById(int $defId): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM sched_def WHERE id=?');
        $st->execute([$defId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    public static function runById(int $runId): ?array
    {
        $st = self::pdo()->prepare('SELECT * FROM sched_run WHERE id=?');
        $st->execute([$runId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /* ───────────── 日志 / 告警 ───────────── */

    public static function log(int $runId, string $message, string $level = 'info', array $ctx = []): void
    {
        self::writeRetry(function () use ($runId, $message, $level, $ctx) {
            $st = self::pdo()->prepare('INSERT INTO sched_log (run_id, level, ts, message, ctx_json) VALUES (?,?,?,?,?)');
            $st->execute([$runId, $level, self::now(), mb_substr($message, 0, 4000), $ctx ? json_encode($ctx, JSON_UNESCAPED_UNICODE) : '']);
        });
    }

    public static function alert(int $runId, string $code, string $kind, string $channel = '', string $result = ''): void
    {
        self::writeRetry(function () use ($runId, $code, $kind, $channel, $result) {
            $st = self::pdo()->prepare('INSERT INTO sched_alert (run_id, code, kind, channel, sent_at, result) VALUES (?,?,?,?,?,?)');
            $st->execute([$runId, $code, $kind, $channel, self::now(), $result]);
        });
    }

    public static function logs(int $runId, int $limit = 200): array
    {
        $st = self::pdo()->prepare('SELECT * FROM sched_log WHERE run_id=? ORDER BY id ASC LIMIT ' . max(1, min(2000, $limit)));
        $st->execute([$runId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 丢弃当前连接，强制下次读写重开（SQLite WAL 下解决“旧快照无法升级为写”）。
     * 复用项目已有护栏：Database::closeForOrchestrate()（2026-10-16 P0-2，专为双进程争锁准备的）。
     */
    public static function refresh(): void
    {
        $pdo = self::pdo();
        if (strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) !== 'sqlite') { return; }
        try {
            if (method_exists('Database', 'closeForOrchestrate')) { Database::closeForOrchestrate(); return; }
            $pdo->exec('BEGIN IMMEDIATE'); $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            try { $pdo->exec('ROLLBACK'); } catch (Throwable $x) {}
        }
    }

    /** 记账类写入：失败重试；最终仍失败则【落盘留痕】，绝不静默丢弃 */
    private static function writeRetry(callable $fn, int $times = 8, string $label = 'write'): bool
    {
        for ($i = 0; $i < $times; $i++) {
            try { $fn(); return true; }
            catch (Throwable $e) {
                $m = strtolower($e->getMessage());
                if (strpos($m, 'locked') === false && strpos($m, 'busy') === false) {
                    self::noteWriteFailure($label, $e->getMessage());
                    return false;
                }
                usleep(150000 * ($i + 1));   // 150ms 递增，总约 5.4s
            }
        }
        self::noteWriteFailure($label, '重试耗尽（锁未释放）');
        return false;
    }

    /** 记账失败落盘（logs/sched/_write_failures.log），便于事后对账 */
    private static function noteWriteFailure(string $label, string $why): void
    {
        $dir = dirname(__DIR__) . '/logs/sched';
        @mkdir($dir, 0777, true);
        @file_put_contents($dir . '/_write_failures.log', date('c') . "\t{$label}\t{$why}\n", FILE_APPEND);
    }
}
