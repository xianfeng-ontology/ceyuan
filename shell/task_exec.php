<?php
/**
 * task_exec.php —— 执行一个 sched_run（子进程入口）
 * ────────────────────────────────────────────────────────────────────────
 * 为什么单独起进程：PHP 无超时隔离能力，只有把执行体放进子进程，父进程才能
 * 在超时后【硬杀】它。本脚本由 task_worker.php 用 proc_open 拉起。
 *
 * 用法：php shell/task_exec.php --run-id=123 --worker=w1
 * 退出码：0 成功；1 失败；2 参数/认领失败
 */
require_once __DIR__ . '/../core/Database.php';
require_once __DIR__ . '/../core/TaskQueue.php';

$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)(?:=(.*))?$/', $a, $m)) { $opts[$m[1]] = $m[2] ?? true; }
}
$runId = (int) ($opts['run-id'] ?? 0);
$worker = (string) ($opts['worker'] ?? php_uname('n'));
if ($runId <= 0) { fwrite(STDERR, "缺少 --run-id\n"); exit(2); }

$root = dirname(__DIR__);
$run = TaskQueue::runById($runId);
if (!$run) { fwrite(STDERR, "run {$runId} 不存在\n"); exit(2); }
if ($run['status'] !== TaskQueue::STATUS_QUEUED) { exit(0); }

$st = Database::pdo()->prepare('SELECT * FROM sched_def WHERE id=?');
$st->execute([(int) $run['def_id']]);
$def = $st->fetch(PDO::FETCH_ASSOC);
if (!$def) { TaskQueue::finish($runId, TaskQueue::STATUS_FAILED, 1, 0, '任务定义已删除'); exit(1); }

$timeout = max(1, (int) $def['timeout_sec']);
if (!TaskQueue::claim($runId, $worker, $timeout + 30)) { exit(0); }   // 别人抢先了

$t0 = microtime(true);
TaskQueue::log($runId, "开始执行 {$def['code']}（worker={$worker}, timeout={$timeout}s）", 'info');

/* 输出落盘：logs/sched/<code>/<Ymd-His>-<runId>.log */
$logDir = $root . '/logs/sched/' . preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $def['code']);
@mkdir($logDir, 0777, true);
$outPath = $logDir . '/' . date('Ymd-His') . '-' . $runId . '.log';
@file_put_contents($outPath, "== {$def['code']} run={$runId} start=" . date('c') . " ==\n");

$params = json_decode((string) $def['params_json'], true);
if (!is_array($params)) { $params = []; }

$status = TaskQueue::STATUS_FAILED;
$exitCode = 1;
$error = '';
$result = null;

try {
    $result = task_exec_invoke((string) $def['handler'], $params, $runId);
    $status = TaskQueue::STATUS_SUCCESS;
    $exitCode = 0;
    TaskQueue::log($runId, '执行成功', 'info', is_array($result) ? $result : []);
} catch (Throwable $e) {
    $error = $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine();
    TaskQueue::log($runId, '执行失败: ' . $error, 'error');
}

$dur = (int) round((microtime(true) - $t0) * 1000);
@file_put_contents($outPath, "== end=" . date('c') . " status={$status} duration={$dur}ms error={$error}\n", FILE_APPEND);
TaskQueue::finish($runId, $status, $exitCode, $dur, $error, $outPath);

/* 回传结果给父进程：父进程以这里为准，避免 SQLite 快照滞后导致误判 */
echo "\n__SCHED_RESULT__" . json_encode([
    'run_id' => $runId, 'status' => $status, 'exit' => $exitCode, 'duration_ms' => $dur, 'error' => $error,
], JSON_UNESCAPED_UNICODE) . "\n";
exit($exitCode);

/**
 * 执行器解析：
 *   builtin:noop          空操作（自测用）
 *   builtin:sleep         params.seconds 秒
 *   builtin:fail          必然失败（自测告警/失败路径）
 *   Class::method         静态调用 fn(array $params, int $runId)
 *   php:相对路径           require 后调用 task_main(array $params, int $runId)
 */
function task_exec_invoke(string $handler, array $params, int $runId)
{
    global $root;

    if (str_starts_with($handler, 'builtin:')) {
        $name = substr($handler, 8);
        if ($name === 'noop') { return ['ok' => true]; }
        if ($name === 'sleep') {
            $sec = min(3600, max(0, (int) ($params['seconds'] ?? 1)));
            for ($i = 0; $i < $sec; $i++) { sleep(1); TaskQueue::heartbeat($runId, 120); }
            return ['slept' => $sec];
        }
        if ($name === 'fail') { throw new RuntimeException('builtin:fail 故意失败'); }
        throw new RuntimeException("未知内置动作: {$name}");
    }

    if (str_starts_with($handler, 'php:')) {
        $rel = substr($handler, 4);
        $file = $root . '/' . ltrim($rel, '/\\');
        if (!is_file($file)) { throw new RuntimeException("处理器文件不存在: {$rel}"); }
        require_once $file;
        if (!function_exists('task_main')) { throw new RuntimeException("{$rel} 未定义 task_main()"); }
        return task_main($params, $runId);
    }

    if (str_contains($handler, '::')) {
        [$class, $method] = explode('::', $handler, 2);
        if (!class_exists($class)) {
            $guess = $root . '/core/' . $class . '.php';
            if (is_file($guess)) { require_once $guess; }
        }
        if (!class_exists($class)) { throw new RuntimeException("类不存在: {$class}"); }
        if (!method_exists($class, $method)) { throw new RuntimeException("方法不存在: {$class}::{$method}"); }
        return $class::$method($params, $runId);
    }

    throw new RuntimeException("无法识别的 handler: {$handler}");
}
