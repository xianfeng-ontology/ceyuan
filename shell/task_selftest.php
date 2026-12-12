<?php
/**
 * TaskSchedule 单测（shell/task_selftest.php）
 * 用法：php shell/task_selftest.php
 * 退出码：0 全过；1 有失败
 */
require_once __DIR__ . '/../core/TaskSchedule.php';

$pass = 0; $fail = 0; $rows = [];

function t(string $name, callable $fn): void
{
    global $pass, $fail, $rows;
    try {
        $r = $fn();
        if ($r === true) { $pass++; $rows[] = "PASS  {$name}"; }
        else { $fail++; $rows[] = "FAIL  {$name}  → {$r}"; }
    } catch (Throwable $e) {
        $fail++; $rows[] = "ERR   {$name}  → " . $e->getMessage();
    }
}

function at(string $s): DateTimeImmutable { return new DateTimeImmutable($s); }
function eq(?DateTimeImmutable $got, string $want, string $name): void
{
    t($name, function () use ($got, $want) {
        if ($got === null) { return "结果为 null，期望 {$want}"; }
        return $got->format('Y-m-d H:i:s') === $want ? true : "得到 " . $got->format('Y-m-d H:i:s') . "，期望 {$want}";
    });
}

/* ① 秒级：单位对齐 */
eq(TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 30, 'unit' => 'second'], at('2026-12-09 10:00:05')),
   '2026-12-09 10:00:30', '每30秒 → 对齐到下一个30秒');

/* ② 分钟级 */
eq(TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 5, 'unit' => 'minute'], at('2026-12-09 10:02:13')),
   '2026-12-09 10:05:00', '每5分钟 → 10:05:00');

/* ③ 小时级 */
eq(TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 2, 'unit' => 'hour'], at('2026-12-09 10:30:00')),
   '2026-12-09 12:00:00', '每2小时 → 12:00:00');

/* ④ 每日 at：当天未到 / 已过 */
eq(TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 1, 'unit' => 'day', 'at' => '09:00'], at('2026-12-09 08:00:00')),
   '2026-12-09 09:00:00', '每日09:00（未到）→ 当天');
eq(TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 1, 'unit' => 'day', 'at' => '09:00'], at('2026-12-09 10:00:00')),
   '2026-12-10 09:00:00', '每日09:00（已过）→ 次日');

/* ⑤ 每周（属性断言：必须落在指定星期、且在 7 天内） */
t('每周一09:00 → 落在周一且 ≤7 天', function () {
    $from = at('2026-12-09 10:00:00');
    $n = TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 1, 'unit' => 'week', 'weekday' => 1, 'at' => '09:00'], $from);
    if ($n === null) { return '返回 null'; }
    if ($n->format('N') !== '1') { return '落在 ' . $n->format('N') . '（期望 1）'; }
    if ($n->format('H:i') !== '09:00') { return '时刻 ' . $n->format('H:i'); }
    $diff = $n->getTimestamp() - $from->getTimestamp();
    return ($diff > 0 && $diff <= 7 * 86400) ? true : "间隔 {$diff}s 越界";
});

/* ⑥ 每月 1 号 */
eq(TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 1, 'unit' => 'month', 'day' => 1, 'at' => '00:00'], at('2026-12-15 10:00:00')),
   '2027-01-01 00:00:00', '每月1号 → 跨年');

/* ⑦ 每月 31 号 → 短月钳制 */
eq(TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 1, 'unit' => 'month', 'day' => 31, 'at' => '00:00'], at('2027-01-31 01:00:00')),
   '2027-02-28 00:00:00', '每月31号 → 2月钳制到28');

/* ⑧ 每 2 天 */
eq(TaskSchedule::nextRunAt(['kind' => 'interval', 'every' => 2, 'unit' => 'day', 'at' => '06:30'], at('2026-12-09 07:00:00')),
   '2026-12-11 06:30:00', '每2天06:30 → +2天');

/* ⑨ 一次性：未来 / 过期 */
eq(TaskSchedule::nextRunAt(['kind' => 'once', 'run_at' => '2026-12-10 03:00:00'], at('2026-12-09 10:00:00')),
   '2026-12-10 03:00:00', '一次性（未来）');
t('一次性（已过期）→ null', function () {
    $r = TaskSchedule::nextRunAt(['kind' => 'once', 'run_at' => '2026-12-01 03:00:00'], at('2026-12-09 10:00:00'));
    return $r === null ? true : '得到 ' . $r->format('Y-m-d H:i:s');
});

/* ⑩ 校验器 */
t('validate 拒绝非法 unit', function () {
    $v = TaskSchedule::validate(['kind' => 'interval', 'every' => 1, 'unit' => 'fortnight']);
    return $v['ok'] === false ? true : '未拒绝';
});
t('validate 拒绝非法 at', function () {
    $v = TaskSchedule::validate(['kind' => 'interval', 'every' => 1, 'unit' => 'day', 'at' => '25:00']);
    return $v['ok'] === false ? true : '未拒绝';
});
t('validate 接受合法 daily', function () {
    $v = TaskSchedule::validate(['kind' => 'interval', 'every' => 1, 'unit' => 'day', 'at' => '09:00']);
    return $v['ok'] === true ? true : '误拒: ' . json_encode($v, JSON_UNESCAPED_UNICODE);
});

/* ⑪ 幂等性：从"上次结果"再算一次，必须继续前进（不会卡住） */
t('连续推进不回头', function () {
    $spec = ['kind' => 'interval', 'every' => 1, 'unit' => 'hour'];
    $t0 = at('2026-12-09 10:00:00');
    $t1 = TaskSchedule::nextRunAt($spec, $t0);
    $t2 = TaskSchedule::nextRunAt($spec, $t1);
    if ($t1 === null || $t2 === null) { return '返回 null'; }
    return ($t2 > $t1 && $t1 > $t0) ? true : '未单调前进';
});

foreach ($rows as $r) { echo $r . "\n"; }
echo "\n总计: PASS {$pass} / FAIL {$fail}\n";
exit($fail === 0 ? 0 : 1);
