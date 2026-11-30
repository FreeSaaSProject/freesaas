<?php
declare(strict_types=1);

/**
 * Plan periods (pure date math, no DB). Setting `month_basis` decides what a plan month is:
 *  - `calendar` (default): the calendar month; its Monday weeks are clipped to the month, so a border week is
 *    split between the two months by its days;
 *  - `weeks`: the set of weeks whose Thursday falls in that month, so a border week belongs to exactly one month.
 *
 * Time bounds everywhere: `from` = 00:00 of the first day, `to` = 00:00 of the last day (inclusive day),
 * `end` = 00:00 of the day after the last one (exclusive bound for `DT >= from AND DT < end`).
 */
final class BudgetPeriods
{
    public const BASES = ['calendar', 'weeks'];

    /**
     * Resolved month basis: an explicit valid `$basis`, else setting `month_basis` (through `budget.settings.resolve`,
     * `$context` may carry ym / branch_id / scope).
     *
     * @param array<string,mixed> $context
     */
    public static function basis(?string $basis = null, array $context = []): string
    {
        if ($basis === null || !in_array($basis, self::BASES, true)) {
            $basis = class_exists('BudgetSettings') ? (string)BudgetSettings::get('month_basis', $context + ['scope' => 'period']) : 'calendar';
        }
        return $basis === 'weeks' ? 'weeks' : 'calendar';
    }

    /** Monday of the week containing $date (Y-m-d). */
    public static function weekStart(string $date): string
    {
        $ts = strtotime($date);
        if ($ts === false) {
            $ts = time();
        }
        $dow = (int)date('N', $ts);
        $monday = $dow > 1 ? (int)strtotime('-' . ($dow - 1) . ' days', $ts) : $ts;
        return date('Y-m-d', $monday);
    }

    /**
     * Mondays from $fromDate through $toDate (inclusive), normalized.
     *
     * @return list<string> Y-m-d
     */
    public static function listMondays(string $fromDate, string $toDate): array
    {
        $from = self::weekStart($fromDate);
        $to = self::weekStart($toDate);
        if ($to < $from) {
            return [];
        }
        $out = [];
        for ($d = $from, $guard = 0; $d <= $to && $guard < 2000; $guard++) {
            $out[] = $d;
            $d = date('Y-m-d', (int)strtotime($d . ' +7 days'));
        }
        return $out;
    }

    /**
     * Weeks of the plan month with their day weights. `calendar`: every Monday week that intersects the month,
     * `days` = its days inside the month, from / to / end clipped to the month. `weeks`: the weeks whose Thursday
     * is in the month, `days` = their days inside the month (at least 1), from / to / end = the whole week.
     *
     * @return list<array{week_start:string,days:int,from:int,to:int,end:int}>
     */
    public static function weeksInMonth(string $periodYm, ?string $basis = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return [];
        }
        $basis = self::basis($basis, ['ym' => $periodYm]);
        $from = $periodYm . '-01';
        $to = date('Y-m-t', (int)strtotime($from));
        $out = [];
        foreach (self::listMondays($from, $to) as $week) {
            $sunday = date('Y-m-d', (int)strtotime($week . ' +6 days'));
            if ($basis === 'calendar') {
                $first = max($week, $from);
                $last = min($sunday, $to);
                $days = (int)round(((int)strtotime($last . ' 12:00:00') - (int)strtotime($first . ' 12:00:00')) / 86400) + 1;
                $out[] = [
                    'week_start' => $week,
                    'days' => $days,
                    'from' => (int)strtotime($first . ' 00:00:00'),
                    'to' => (int)strtotime($last . ' 00:00:00'),
                    'end' => (int)strtotime($last . ' 00:00:00 +1 day'),
                ];
                continue;
            }
            $weekYm = date('Y-m', (int)strtotime($week . ' +3 days'));
            if ($weekYm !== $periodYm) {
                continue;
            }
            $days = 0;
            for ($i = 0; $i < 7; $i++) {
                $d = date('Y-m-d', (int)strtotime($week . ' +' . $i . ' days'));
                if (substr($d, 0, 7) === $periodYm) {
                    $days++;
                }
            }
            $out[] = [
                'week_start' => $week,
                'days' => max(1, $days),
                'from' => (int)strtotime($week . ' 00:00:00'),
                'to' => (int)strtotime($sunday . ' 00:00:00'),
                'end' => (int)strtotime($week . ' +7 days 00:00:00'),
            ];
        }
        return $out;
    }

    /**
     * Bounds of the plan month: `calendar` — first .. last day of the month; `weeks` — Monday of the first week ..
     * Sunday of the last one. `to` is 00:00 of the last day, `end` the exclusive bound.
     *
     * @return array{from:int,to:int,end:int,basis:string,weeks:list<array{week_start:string,days:int,from:int,to:int,end:int}>}|null
     */
    public static function monthSpan(string $periodYm, ?string $basis = null): ?array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return null;
        }
        $basis = self::basis($basis, ['ym' => $periodYm]);
        $weeks = self::weeksInMonth($periodYm, $basis);
        if ($basis === 'calendar') {
            $first = $periodYm . '-01';
            return [
                'from' => (int)strtotime($first . ' 00:00:00'),
                'to' => (int)strtotime(date('Y-m-t', (int)strtotime($first)) . ' 00:00:00'),
                'end' => (int)strtotime($first . ' 00:00:00 +1 month'),
                'basis' => $basis,
                'weeks' => $weeks,
            ];
        }
        if ($weeks === []) {
            return null;
        }
        $first = (string)$weeks[0]['week_start'];
        $last = (string)$weeks[count($weeks) - 1]['week_start'];
        return [
            'from' => (int)strtotime($first . ' 00:00:00'),
            'to' => (int)strtotime($last . ' +6 days 00:00:00'),
            'end' => (int)strtotime($last . ' +7 days 00:00:00'),
            'basis' => $basis,
            'weeks' => $weeks,
        ];
    }
}
