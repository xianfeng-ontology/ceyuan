<?php
/**
 * task_worker.php —— 调度执行器（P1）
 * ────────────────────────────────────────────────────────────────────────
 * 定位：**worker 自己就是调度器**，不依赖 Windows 计划任务、不依赖外部 cron。
 *
 * 一轮（tick）做三件事：
 *   ① 派发：扫 sched_def 到期项 → 幂等入队 sched_run → 推进 next_run_at
 *   ② 执行：认领 queued 实例 → proc_open 起子进程 → 超时则【硬杀】
 *   ③ 收尾：写状态/耗时/日志/告警
 *
 * 用法：
 *   php shell/task_worker.php --once            跑一轮后退出（调试/兜底）
 *   php shell/task_worker.php --drain           清空队列后退出
 *   php shell/task_worker.php --run=CODE        立即执行指定任务
 *   php shell/task_worker.php --loop --sleep=1  常驻（P2 用）
 *   可选：--max=10（单轮最多执行数）
 *
 * 退出码：0 正常；1 有失败实例（仅 --once/--drain 时）
 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/TaskQueue.php';
require_once __DIR__ . '/../core/TaskSchedule.php';

$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}
$once   = isset($opts['once']);
$drain  = isset($opts['drain']);
$loop   = isset($opts['loop']);
$runOne = isset($opts['run']) ? (string) $opts['run'] : null;
$max    = max(1, (int) ($opts['max'] ?? 20));
$sleep  = max(1, (int) ($opts['sleep'] ?? 1));
$worker = gethostname() . '#' . getmypid();

if (!$once && !$drain && !$loop && $runOne === null) { $once = true; }   // 默认跑一轮

function say(string $m): void { echo '[' . date('H:i:s') . "] {$m}\n"; }

/* ───────── ① 派发 ───────── */
function dispatch_due(): int
{
    $n = 0;
    foreach (TaskQueue::dueDefs(200) as $def) {
        $scheduled = (string) $def['next_run_at'];
        try {
            $spec = json_decode((string) $def['schedule_spec'], true);
            if (!is_array($spec)) { $spec = []; }
            $spec['kind'] = (string) $def['schedule_kind'];

            $runId = TaskQueue::enqueue($def, $scheduled, 1);
            if ($runId !== null) { $n++; say("派发 {$def['code']} @ {$scheduled} → run#{$runId}"); }

            /* 推进：以 max(scheduled, now) 为基准，避免停机后补跑历史积压 */
            $base = new DateTimeImmutable(max($scheduled, date('Y-m-d H:i:s')));
            $next = TaskSchedule::nextRunAt($spec, $base);
            TaskQueue::advance((int) $def['id'], $next ? $next->format('Y-m-d H:i:s') : null, $scheduled);
        } catch (Throwable $e) {
            say("派发失败 {$def['code']}: " . $e->getMessage());
            TaskQueue::advance((int) $def['id'], null, null);   // 停止空转，待人工修
        }
    }
    return $n;
}

/* ───────── ② 执行 ───────── */
function run_child(int $runId, int $timeoutSec, string $worker): array
{
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/task_exec.php')
         . ' --run-id=' . $runId . ' --worker=' . escapeshellarg($worker);

    /* ❗Windows 上 proc_open 的管道不支持真正的非阻塞：stream_get_contents 会阻塞到子进程退出，
       导致超时判断晚到（实测 3s 任务被拖到 61s 才杀）。
       改用【文件重定向】：父进程只轮询进程状态，不读管道，才能准时下手。 */
    $tmpDir = sys_get_temp_dir();
    $outFile = @tempnam($tmpDir, 'sched_out_');
    $errFile = @tempnam($tmpDir, 'sched_err_');
    $desc = [1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']];
    $proc = @proc_open($cmd, $desc, $pipes);
    if (!is_resource($proc)) {
        TaskQueue::finish($runId, TaskQueue::STATUS_FAILED, 1, 0, 'proc_open 失败');
        return ['exit' => 1, 'out' => '', 'err' => 'proc_open 失败', 'timeout' => false];
    }

    $t0 = microtime(true);
    $deadline = $t0 + $timeoutSec + 5;   // 给子进程自身收尾留 5s 余量
    $timedOut = false; $exit = 0;
    $dbg = getenv('SCHED_DEBUG') === '1';
    if ($dbg) { fwrite(STDERR, sprintf("[dbg] run=%d timeout=%ds deadline=+%.1fs\n", $runId, $timeoutSec, $deadline - $t0)); }

    while (true) {
        $st = proc_get_status($proc);
        if (!$st['running']) { $exit = (int) $st['exitcode']; break; }
        if (microtime(true) >= $deadline) {
            if ($dbg) { fwrite(STDERR, sprintf("[dbg] run=%d 触发超时，已过 %.1fs\n", $runId, microtime(true) - $t0)); }
            $timedOut = true;
            /* Windows 下 proc_terminate 只能杀父壳，必须 taskkill /T 连子进程一起杀 */
            if (DIRECTORY_SEPARATOR === '\\') { @exec('taskkill /F /T /PID ' . (int) $st['pid'] . ' 2>&1'); }
            @proc_terminate($proc, 9);
            $exit = -1;
            /* ❗给 SQLite 一点时间释放被杀进程遗留的写锁 */
            usleep(400000);
            /* ❗丢弃父进程的旧连接：WAL 下旧快照无法升级为写（否则 finish 永远失败） */
            TaskQueue::refresh();
            break;
        }
        usleep(150000);
    }
    @proc_close($proc);

    $out = (string) @file_get_contents($outFile);
    $err = (string) @file_get_contents($errFile);
    @unlink($outFile); @unlink($errFile);

    if ($timedOut) {
        $dur = (int) round((microtime(true) - $t0) * 1000);
        TaskQueue::refresh();
        TaskQueue::finish($runId, TaskQueue::STATUS_TIMEOUT, null, $dur, "超时（>{$timeoutSec}s）已被硬杀");
        TaskQueue::log($runId, "超时硬杀（timeout={$timeoutSec}s）", 'error');
        TaskQueue::alert($runId, '', 'timeout', 'none', '已记录（渠道 P3 接入）');
    }
    return ['exit' => $exit, 'out' => $out, 'err' => $err, 'timeout' => $timedOut];
}

function execute_queued(int $max): array
{
    global $worker;
    $stat = ['ok' => 0, 'fail' => 0, 'timeout' => 0];
    $runs = TaskQueue::queuedRuns($max);
    if (!$runs) { return $stat; }

    $stDef = Database::pdo()->prepare('SELECT * FROM sched_def WHERE id=?');
    foreach ($runs as $r) {
        $stDef->execute([(int) $r['def_id']]);
        $def = $stDef->fetch(PDO::FETCH_ASSOC);
        $timeout = $def ? max(1, (int) $def['timeout_sec']) : 300;

        say("执行 run#{$r['id']} {$r['code']}（timeout={$timeout}s）");
        $res = run_child((int) $r['id'], $timeout, $worker);

        /* ❗子进程已退出：丢弃父进程旧连接（WAL 旧快照无法升级为写），否则后续重试排程会锁死 */
        TaskQueue::refresh();

        if ($res['timeout']) {
            $stat['timeout']++;
            say("  ⏱ run#{$r['id']} 超时已硬杀");
            maybe_retry($r, $def, 'timeout');
            continue;
        }

        /* 以子进程回传的 __SCHED_RESULT__ 为准（SQLite WAL 下父进程读到的是旧快照） */
        $child = null;
        if (preg_match('/__SCHED_RESULT__(\{[^\n]*\})/', (string) $res['out'], $m)) {
            $child = json_decode($m[1], true);
        }

        if (is_array($child)) {
            $ok     = (($child['status'] ?? '') === TaskQueue::STATUS_SUCCESS);
            $errMsg = (string) ($child['error'] ?? '');
            $dur    = (int) ($child['duration_ms'] ?? 0);
        } else {
            /* 没有回传（子进程异常崩溃）⇒ 刷新快照后读库，并把 stderr 计入现场 */
            TaskQueue::refresh();
            $cur    = TaskQueue::runById((int) $r['id']);
            $ok     = $cur && $cur['status'] === TaskQueue::STATUS_SUCCESS;
            $errMsg = (string) ($cur['error'] ?? '') ?: trim((string) $res['err']);
            $dur    = (int) ($cur['duration_ms'] ?? 0);
        }

        if ($ok) {
            $stat['ok']++;
            say("  ✔ run#{$r['id']} 成功（{$dur}ms）");
        } else {
            $stat['fail']++;
            say("  ✘ run#{$r['id']} 失败: " . ($errMsg !== '' ? $errMsg : '无错误信息（退出码 ' . $res['exit'] . '）'));
            TaskQueue::log((int) $r['id'], '执行失败: ' . $errMsg, 'error');
            TaskQueue::alert((int) $r['id'], (string) $r['code'], 'fail', 'none', '已记录（渠道 P3 接入）');
            maybe_retry($r, $def, 'fail');
        }
    }
    return $stat;
}

/* ───────── ②' 重试 / 回收 ───────── */

/** 失败或超时后：未达上限则退避重排，达上限则置 dead 并告警 */
function maybe_retry(array $run, ?array $def, string $kind): void
{
    $attempt = (int) $run['attempt'];
    $max = max(1, (int) ($def['max_attempts'] ?? 1));
    if ($attempt < $max) {
        $base = max(1, (int) ($def['retry_delay_sec'] ?? 60));
        $delay = min(3600, $base * (2 ** max(0, $attempt - 1)));
        $scheduled = date('Y-m-d H:i:s', time() + $delay);
        $rid = TaskQueue::enqueue($def, $scheduled, $attempt + 1);
        TaskQueue::log((int) $run['id'], "已排程第 " . ($attempt + 1) . " 次尝试（{$delay}s 后）", 'warn');
        say("  ↻ 重试排程 attempt=" . ($attempt + 1) . " @ {$scheduled}" . ($rid ? " (run#{$rid})" : ' (已存在)'));
    } else {
        TaskQueue::finish((int) $run['id'], TaskQueue::STATUS_DEAD, 1, (int) ($run['duration_ms'] ?? 0), '重试次数已耗尽');
        TaskQueue::alert((int) $run['id'], (string) $run['code'], 'dead', 'none', '重试耗尽');
        say("  ☠ 已达最大重试次数（{$max}），标记 dead");
    }
}

/** 租约过期的 running 实例 → 判超时 + 告警 + 按策略重试（worker 失联后的自愈） */
function reclaim_stuck(): int
{
    $n = 0;
    foreach (TaskQueue::stuckRuns(50) as $r) {
        TaskQueue::refresh();
        TaskQueue::finish((int) $r['id'], TaskQueue::STATUS_TIMEOUT, null, (int) ($r['duration_ms'] ?? 0), '租约过期（worker 失联或进程被杀）');
        TaskQueue::log((int) $r['id'], '租约过期，判为超时并回收', 'error');
        TaskQueue::alert((int) $r['id'], (string) $r['code'], 'stuck', 'none', '租约回收');
        say("  ♻ 回收 run#{$r['id']} {$r['code']}（租约于 {$r['lease_until']} 过期）");
        maybe_retry($r, TaskQueue::defById((int) $r['def_id']), 'stuck');
        $n++;
    }
    return $n;
}

/* ───────── 主流程 ───────── */
say("worker={$worker} 模式=" . ($loop ? 'loop' : ($drain ? 'drain' : ($runOne !== null ? "run:{$runOne}" : 'once'))));

if ($runOne !== null) {
    $def = TaskQueue::defByCode($runOne);
    if (!$def) { say("任务不存在: {$runOne}"); exit(2); }
    $now = date('Y-m-d H:i:s');
    $runId = TaskQueue::enqueue($def, $now, 1);
    say($runId ? "已入队 run#{$runId}" : '已在队列中（幂等）');
    $stat = execute_queued($max);
    exit(($stat['fail'] + $stat['timeout']) > 0 ? 1 : 0);
}

if ($drain) {
    $total = ['ok' => 0, 'fail' => 0, 'timeout' => 0];
    for ($i = 0; $i < 50; $i++) {
        dispatch_due();
        $s = execute_queued($max);
        $total['ok'] += $s['ok']; $total['fail'] += $s['fail']; $total['timeout'] += $s['timeout'];
        if ($s['ok'] + $s['fail'] + $s['timeout'] === 0) { break; }
    }
    say("drain 完成: 成功 {$total['ok']} / 失败 {$total['fail']} / 超时 {$total['timeout']}");
    exit(($total['fail'] + $total['timeout']) > 0 ? 1 : 0);
}

if ($loop) {
    $hbFile = (string) ($opts['heartbeat-file'] ?? (dirname(__DIR__) . '/logs/sched/worker.heartbeat'));
    @mkdir(dirname($hbFile), 0777, true);
    $recycleTasks = max(1, (int) ($opts['recycle-tasks'] ?? 500));
    $recycleSec   = max(5, (int) ($opts['recycle-sec'] ?? 3600));
    $startedAt = time(); $done = 0;
    say("进入常驻循环（sleep={$sleep}s, 每 {$recycleTasks} 任务或 {$recycleSec}s 自回收）");
    while (true) {
        try {
            dispatch_due();
            reclaim_stuck();
            $s = execute_queued($max);
            $done += $s['ok'] + $s['fail'] + $s['timeout'];
            @file_put_contents($hbFile, time() . "|{$worker}|{$done}");

            if ($done >= $recycleTasks || (time() - $startedAt) >= $recycleSec) {
                say("自回收退出（已处理 {$done} 个任务，存活 " . (time() - $startedAt) . 's），交给守护进程重启');
                exit(0);
            }
        } catch (Throwable $e) {
            say('循环异常（已吞掉，不退出）: ' . $e->getMessage());
            @file_put_contents($hbFile, time() . "|{$worker}|ERR");
        }
        sleep($sleep);
    }
}

/* --once */
reclaim_stuck();
$dispatched = dispatch_due();
$stat = execute_queued($max);
say("本轮: 派发 {$dispatched} / 成功 {$stat['ok']} / 失败 {$stat['fail']} / 超时 {$stat['timeout']}");
exit(($stat['fail'] + $stat['timeout']) > 0 ? 1 : 0);
