<?php
/**
 * TaskSchedule —— 调度时间计算（纯函数，无 IO、无全局状态）
 * ────────────────────────────────────────────────────────────────────────
 * 支持三类：
 *   ① interval：{"every":N,"unit":"second|minute|hour|day|week|month", "at":"HH:MM", "weekday":1-7, "day":1-31, "anchor":"Y-m-d H:i:s"}
 *   ② once    ：{"run_at":"Y-m-d H:i:s"}
 *   ③ cron    ：{"expr":"0 9 * * 1-5"}（由 CronExpr 提供，本类委托）
 *
 * 设计约定（必须先说清，否则行为不可预期）：
 *   · second/minute/hour：按【单位对齐】推进。如每 5 分钟、from=10:02:13 ⇒ 10:05:00。
 *     好处：进程重启/漏跑后不会漂移。
 *   · day/week/month：以 anchor（默认取 from 的当日 0 点）为基准，按 N 倍步长推进，
 *     取第一个严格大于 from 的时刻。at/weekday/day 只在 anchor 上生效。
 *   · month 的 day=31 遇到短月【钳制到当月最后一天】（2 月 → 28/29），不跳过。
 *     理由：业务上"每月 31 号"通常期望"每月最后一天"，跳过会导致整月漏跑。
 *   · 任何计算结果必须【严格大于 from】；无未来时刻返回 null（如一次性任务已过期）。
 */
if (class_exists('TaskSchedule', false)) { return; }

final class TaskSchedule
{
    public const UNITS = ['second', 'minute', 'hour', 'day', 'week', 'month'];

    /**
     * @param array $spec {kind, every?, unit?, at?, weekday?, day?, anchor?, run_at?, expr?}
     * @param DateTimeImmutable $from 基准时刻（不含该时刻本身）
     * @return DateTimeImmutable|null 下一个触发时刻；无则 null
     */
    public static function nextRunAt(array $spec, DateTimeImmutable $from): ?DateTimeImmutable
    {
        $kind = strtolower((string) ($spec['kind'] ?? 'interval'));

        if ($kind === 'once') {
            $at = self::parseTime((string) ($spec['run_at'] ?? ''));
            return ($at !== null && $at > $from) ? $at : null;
        }

        if ($kind === 'cron') {
            $expr = (string) ($spec['expr'] ?? '');
            if ($expr === '') { return null; }
            if (!class_exists('CronExpr', false)) { return null; }   // 未加载则不猜
            return CronExpr::next($expr, $from);
        }

        if ($kind !== 'interval') { return null; }
        return self::nextInterval($spec, $from);
    }

    /** 校验 spec 是否合法（建任务时用） */
    public static function validate(array $spec): array
    {
        $kind = strtolower((string) ($spec['kind'] ?? 'interval'));
        if (!in_array($kind, ['interval', 'cron', 'once'], true)) {
            return ['ok' => false, 'error' => 'kind 必须是 interval / cron / once'];
        }
        if ($kind === 'once') {
            if (self::parseTime((string) ($spec['run_at'] ?? '')) === null) {
                return ['ok' => false, 'error' => 'once 必须提供合法的 run_at（Y-m-d H:i:s）'];
            }
            return ['ok' => true];
        }
        if ($kind === 'cron') {
            $expr = (string) ($spec['expr'] ?? '');
            if ($expr === '') { return ['ok' => false, 'error' => 'cron 必须提供 expr']; }
            return ['ok' => true];
        }
        $unit = strtolower((string) ($spec['unit'] ?? ''));
        if (!in_array($unit, self::UNITS, true)) {
            return ['ok' => false, 'error' => 'unit 必须是 ' . implode('/', self::UNITS)];
        }
        $every = (int) ($spec['every'] ?? 0);
        if ($every < 1) { return ['ok' => false, 'error' => 'every 必须 >= 1']; }
        if (isset($spec['at']) && self::parseClock((string) $spec['at']) === null) {
            return ['ok' => false, 'error' => 'at 必须是 HH:MM'];
        }
        if (isset($spec['weekday']) && ((int) $spec['weekday'] < 1 || (int) $spec['weekday'] > 7)) {
            return ['ok' => false, 'error' => 'weekday 必须是 1-7（1=周一）'];
        }
        if (isset($spec['day']) && ((int) $spec['day'] < 1 || (int) $spec['day'] > 31)) {
            return ['ok' => false, 'error' => 'day 必须是 1-31'];
        }
        return ['ok' => true];
    }

    /* ───────────────────────── 内部实现 ───────────────────────── */

    private static function nextInterval(array $spec, DateTimeImmutable $from): ?DateTimeImmutable
    {
        $n = max(1, (int) ($spec['every'] ?? 1));
        $unit = strtolower((string) ($spec['unit'] ?? 'minute'));
        if (!in_array($unit, self::UNITS, true)) { return null; }

        /* 秒/分/时：按 N 的网格对齐（0,N,2N,…），保证重启/漏跑后不漂移 */
        if ($unit === 'second' || $unit === 'minute' || $unit === 'hour') {
            return self::gridNext($from, $n, $unit);
        }

        /* 日/周/月：以 anchor 为基点按步长推进 */
        $anchor = self::buildAnchor($spec, $from);

        /* 估算起始步数，避免 anchor 很久以前时循环过多次 */
        $k = self::estimateSteps($anchor, $from, $n, $unit);
        if ($k < 0) { $k = 0; }

        for ($i = 0; $i < 5000; $i++, $k++) {
            $cand = self::addSteps($anchor, $k * $n, $unit);
            if ($cand > $from) { return $cand; }
        }
        return null;
    }

    private static function buildAnchor(array $spec, DateTimeImmutable $from): DateTimeImmutable
    {
        $anchorStr = (string) ($spec['anchor'] ?? '');
        $anchor = $anchorStr !== '' ? self::parseTime($anchorStr) : $from->setTime(0, 0, 0);
        if ($anchor === null) { $anchor = $from->setTime(0, 0, 0); }

        /* 周：先对齐到指定星期几（1=周一 … 7=周日） */
        if (isset($spec['weekday'])) {
            $wd = max(1, min(7, (int) $spec['weekday']));
            $cur = (int) $anchor->format('N');
            $anchor = $anchor->modify(($wd - $cur) . ' days');
        }

        /* 月：先设置到指定"日"（超出当月长度则钳制到月末） */
        if (isset($spec['day'])) {
            $anchor = self::setDayClamped($anchor, max(1, min(31, (int) $spec['day'])));
        }

        /* 时:分 */
        $clock = isset($spec['at']) ? self::parseClock((string) $spec['at']) : null;
        if ($clock !== null) {
            $anchor = $anchor->setTime($clock[0], $clock[1], 0);
        } else {
            $anchor = $anchor->setTime(0, 0, 0);
        }

        return $anchor;
    }

    private static function estimateSteps(DateTimeImmutable $anchor, DateTimeImmutable $from, int $n, string $unit): int
    {
        if ($anchor >= $from) { return 0; }
        $diffSec = $from->getTimestamp() - $anchor->getTimestamp();
        $per = match ($unit) {
            'day'   => 86400,
            'week'  => 604800,
            'month' => 2592000,   // 估算用
            default => 86400,
        };
        return (int) floor($diffSec / ($per * $n));
    }

    private static function addSteps(DateTimeImmutable $anchor, int $steps, string $unit): DateTimeImmutable
    {
        if ($steps <= 0) { return $anchor; }
        if ($unit === 'month') {
            /* ❗不能先 modify('+N months') 再钳制：PHP 下 1月31日 +1月 会溢出到 3月3日，
               钳制已来不及。必须先算出目标年月，再按“原 anchor 的日”钳制到该月长度。 */
            $day = (int) $anchor->format('j');
            $total = ((int) $anchor->format('Y')) * 12 + ((int) $anchor->format('n') - 1) + $steps;
            $y = intdiv($total, 12);
            $m = ($total % 12) + 1;
            $last = (int) $anchor->setDate($y, $m, 1)->format('t');
            return $anchor->setDate($y, $m, min($day, $last));
        }
        return $anchor->modify('+' . $steps . ' ' . $unit);
    }

    /** 按 N 的网格取下一个时刻（在秒/分/时内对齐，允许自然进位） */
    private static function gridNext(DateTimeImmutable $from, int $n, string $unit): DateTimeImmutable
    {
        switch ($unit) {
            case 'second':
                $base = $from->setTime((int) $from->format('H'), (int) $from->format('i'), 0);
                $step = ((int) floor(((int) $from->format('s')) / $n) + 1) * $n;
                return $base->modify('+' . $step . ' seconds');
            case 'minute':
                $base = $from->setTime((int) $from->format('H'), 0, 0);
                $step = ((int) floor(((int) $from->format('i')) / $n) + 1) * $n;
                return $base->modify('+' . $step . ' minutes');
            default: /* hour */
                $base = $from->setTime(0, 0, 0);
                $step = ((int) floor(((int) $from->format('G')) / $n) + 1) * $n;
                return $base->modify('+' . $step . ' hours');
        }
    }

    private static function setDayClamped(DateTimeImmutable $dt, int $day): DateTimeImmutable
    {
        $last = (int) $dt->format('t');
        return $dt->setDate((int) $dt->format('Y'), (int) $dt->format('n'), min($day, $last));
    }

    private static function truncate(DateTimeImmutable $dt, string $unit): DateTimeImmutable
    {
        $y = (int) $dt->format('Y'); $m = (int) $dt->format('n'); $d = (int) $dt->format('j');
        return match ($unit) {
            'second' => $dt->setTime((int) $dt->format('H'), (int) $dt->format('i'), (int) $dt->format('s')),
            'minute' => $dt->setTime((int) $dt->format('H'), (int) $dt->format('i'), 0),
            'hour'   => $dt->setTime((int) $dt->format('H'), 0, 0),
            'day'    => (new DateTimeImmutable())->setDate($y, $m, $d)->setTime(0, 0, 0),
            default  => $dt,
        };
    }

    /** "Y-m-d H:i:s" / "Y-m-d H:i" / "Y-m-d" */
    public static function parseTime(string $s): ?DateTimeImmutable
    {
        $s = trim($s);
        if ($s === '') { return null; }
        foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $fmt) {
            $dt = DateTimeImmutable::createFromFormat($fmt, $s);
            if ($dt instanceof DateTimeImmutable) {
                $err = DateTimeImmutable::getLastErrors();
                if ($err === false || ($err['warning_count'] === 0 && $err['error_count'] === 0)) { return $dt; }
            }
        }
        return null;
    }

    /** "HH:MM" */
    private static function parseClock(string $s): ?array
    {
        if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($s), $m)) { return null; }
        $h = (int) $m[1]; $i = (int) $m[2];
        if ($h > 23 || $i > 59) { return null; }
        return [$h, $i];
    }
}
