<?php
declare(strict_types=1);

/**
 * Self-service vacation picker (oper "режим заявления отпуска").
 * Offers N-day windows of a year that avoid blocked periods and same-role colleagues' leave.
 */
final class VacationsWizard
{
    /**
     * Blocked intervals for a user/year: configured blackout windows + planned leave of colleagues
     * (same role) and of the user. Dates are midnight unix timestamps, end inclusive.
     *
     * @return list<array{start:int,end:int,days:int,kind:string,user_id:int,label:string}>
     */
    public static function closedIntervals(int $userId, int $year): array
    {
        $out = [];
        foreach (VacationsConfig::blackoutPeriods() as $p) {
            $start = (int)mktime(0, 0, 0, $p['m1'], $p['d1'], $year);
            $endYear = ($p['m2'] < $p['m1'] || ($p['m2'] === $p['m1'] && $p['d2'] < $p['d1'])) ? $year + 1 : $year;
            $end = (int)mktime(0, 0, 0, $p['m2'], $p['d2'], $endYear);
            $out[] = [
                'start' => $start,
                'end' => $end,
                'days' => self::daysBetween($start, $end),
                'kind' => 'blackout',
                'user_id' => 0,
                'label' => $p['label'],
            ];
        }

        $yearStart = (int)mktime(0, 0, 0, 1, 1, $year);
        $yearEnd = (int)mktime(0, 0, 0, 1, 1, $year + 1);
        $users = VacationsConfig::conflictByRole() ? VacationsRepository::colleagueIds($userId) : [$userId];
        if (!in_array($userId, $users, true)) {
            $users[] = $userId;
        }
        foreach (VacationsRepository::onLeaveBetween($yearStart, $yearEnd, null, true) as $r) {
            if (!in_array($r['user_id'], $users, true)) {
                continue;
            }
            $out[] = [
                'start' => $r['dt_start'],
                'end' => $r['dt_end'],
                'days' => self::daysBetween($r['dt_start'], $r['dt_end']),
                'kind' => 'leave',
                'user_id' => $r['user_id'],
                'label' => '',
            ];
        }
        usort($out, static function (array $a, array $b): int {
            return $a['start'] <=> $b['start'] ?: $a['end'] <=> $b['end'];
        });
        return $out;
    }

    /**
     * Free windows of $len days starting on any day of $year (not in the past).
     *
     * @param list<array{start:int,end:int}> $closed
     * @return list<array{start:int,end:int}>
     */
    public static function windows(int $year, int $len, array $closed, ?int $todayTs = null): array
    {
        if ($len < 1 || $year < 1970 || $year > 2100) {
            return [];
        }
        $todayTs = $todayTs ?? (int)mktime(0, 0, 0);
        $days = (int)date('L', (int)mktime(0, 0, 0, 1, 1, $year)) + 365;
        $out = [];
        for ($i = 1; $i <= $days; $i++) {
            $start = (int)mktime(0, 0, 0, 1, $i, $year);
            if ($start < $todayTs) {
                continue;
            }
            $end = (int)mktime(0, 0, 0, 1, $i + $len - 1, $year);
            $free = true;
            foreach ($closed as $c) {
                if ($c['start'] <= $end && $c['end'] >= $start) {
                    $free = false;
                    break;
                }
            }
            if ($free) {
                $out[] = ['start' => $start, 'end' => $end];
            }
        }
        return $out;
    }

    /**
     * Wizard state for the page / agent: balance, window length options, free windows, closed intervals.
     *
     * @return array<string,mixed>
     */
    public static function state(int $userId, int $year, ?int $len = null): array
    {
        $limit = VacationsConfig::annualLimit();
        $left = max(0, VacationsRepository::leaveLeft($userId, $year, $limit));
        $options = self::lengthOptions($left);
        $len = self::snapLength($options, $len);
        $closed = self::closedIntervals($userId, $year);
        $windows = $len > 0 ? self::windows($year, $len, $closed) : [];
        return [
            'user_id' => $userId,
            'year' => $year,
            'limit' => $limit,
            'left' => $left,
            'len' => $len,
            'lengths' => $options,
            'min_len' => $options !== [] ? min($options) : 0,
            'max_len' => $options !== [] ? max($options) : 0,
            'min_days' => VacationsConfig::wizardMinDays(),
            'windows' => $windows,
            'closed' => $closed,
        ];
    }

    /**
     * Allowed leave lengths (days, ascending) for the remaining balance.
     * A leave is min..max days; the remainder after it is either 0 or at least min,
     * so a 24-day booking of 28 (4 days left, below the 7-day minimum) is not allowed.
     * A balance below min can only be booked whole.
     *
     * @return list<int>
     */
    public static function lengthOptions(int $left): array
    {
        if ($left < 1) {
            return [];
        }
        $min = VacationsConfig::wizardMinDays();
        $top = min(VacationsConfig::wizardMaxDays(), $left);
        $out = [];
        for ($n = 1; $n <= $top; $n++) {
            if ($n < $min && $n !== $left) {
                continue;
            }
            $rest = $left - $n;
            if ($rest === 0 || $rest >= $min) {
                $out[] = $n;
            }
        }
        if ($out === []) {
            // Max leave is too short to leave a valid remainder: drop the remainder rule.
            for ($n = min($min, $left); $n <= $top; $n++) {
                $out[] = $n;
            }
        }
        return $out;
    }

    /**
     * Nearest allowed length to $want (default 14).
     *
     * @param list<int> $options
     */
    public static function snapLength(array $options, ?int $want): int
    {
        if ($options === []) {
            return 0;
        }
        $want = ($want !== null && $want > 0) ? $want : 14;
        $best = $options[0];
        foreach ($options as $n) {
            if (abs($n - $want) < abs($best - $want)) {
                $best = $n;
            }
        }
        return $best;
    }

    /**
     * Book a window chosen from the wizard. Re-validates against the live state.
     *
     * @return int new row id
     * @throws InvalidArgumentException
     */
    public static function book(int $userId, int $year, string $slot, ?int $len = null): int
    {
        if ($userId < 1) {
            throw new InvalidArgumentException(t('vacations.err.user_required'));
        }
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})_(\d{4}-\d{2}-\d{2})$/', $slot, $m)) {
            throw new InvalidArgumentException(t('vacations.wizard.err.slot'));
        }
        $start = (int)strtotime($m[1] . ' 00:00:00');
        $end = (int)strtotime($m[2] . ' 00:00:00');
        $state = self::state($userId, $year, $len);
        if ($len !== null && $len !== $state['len']) {
            throw new InvalidArgumentException(t('vacations.wizard.err.length', [
                'min' => (int)$state['min_len'],
                'max' => (int)$state['max_len'],
            ]));
        }
        $ok = false;
        foreach ($state['windows'] as $w) {
            if ($w['start'] === $start && $w['end'] === $end) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            throw new InvalidArgumentException(t('vacations.wizard.err.unavailable'));
        }
        if (VacationsRepository::hasOverlapFor($userId, 1, $start, $end)) {
            throw new InvalidArgumentException(t('vacations.err.overlap'));
        }
        return VacationsRepository::createRequest($userId, $start, $end, Auth::userId());
    }

    /**
     * Unpaid leave of any length from $start (YYYY-MM-DD), up to the configured maximum.
     * No balance, blackout or colleague checks; only the past and own overlaps are refused.
     *
     * @return int new row id
     * @throws InvalidArgumentException
     */
    public static function bookUnpaid(int $userId, string $start, int $days): int
    {
        if ($userId < 1) {
            throw new InvalidArgumentException(t('vacations.err.user_required'));
        }
        if (!VacationsConfig::unpaidEnabled()) {
            throw new InvalidArgumentException(t('vacations.wizard.err.unpaid_off'));
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
            throw new InvalidArgumentException(t('vacations.err.dates'));
        }
        $max = VacationsConfig::unpaidMaxDays();
        if ($days < 1 || $days > $max) {
            throw new InvalidArgumentException(t('vacations.wizard.err.unpaid_days', ['max' => $max]));
        }
        $from = (int)strtotime($start . ' 00:00:00');
        if ($from < 1 || date('Y-m-d', $from) !== $start) {
            throw new InvalidArgumentException(t('vacations.err.dates'));
        }
        if ($from < (int)mktime(0, 0, 0)) {
            throw new InvalidArgumentException(t('vacations.wizard.err.past'));
        }
        $end = (int)mktime(0, 0, 0, (int)date('n', $from), (int)date('j', $from) + $days - 1, (int)date('Y', $from));
        if (VacationsRepository::hasOverlapAnyType($userId, $from, $end)) {
            throw new InvalidArgumentException(t('vacations.err.overlap'));
        }
        return VacationsRepository::createUnpaidRequest($userId, $from, $end, Auth::userId());
    }

    public static function slotValue(int $start, int $end): string
    {
        return date('Y-m-d', $start) . '_' . date('Y-m-d', $end);
    }

    private static function daysBetween(int $start, int $end): int
    {
        return (int)round(($end - $start) / 86400) + 1;
    }
}
