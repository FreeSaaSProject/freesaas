<?php
declare(strict_types=1);

/**
 * Distribution of spend by budget article (article = ledger type subtree) averaged to monthly values over a
 * window of full plan months (bounds by setting `month_basis`, calendar by default). Nothing here is stored; plan
 * variants are built by BudgetScenarios.
 */
final class BudgetAnalytics
{
    public const WINDOWS = ['r12', 'year', 'all'];
    /** Same list as BudgetScenarios::VARIANTS. */
    public const VARIANTS = ['pess', 'base', 'opt'];

    /**
     * Calendar months of the window, oldest first (YYYY-MM). The current (partial) month is never included
     * unless it is the only month there is.
     *
     * @return list<string>
     */
    public static function months(string $window, ?int $now = null, int $branchId = -1): array
    {
        $now = $now ?? time();
        if (!in_array($window, self::WINDOWS, true)) {
            $window = 'r12';
        }
        $curStart = (int)mktime(0, 0, 0, (int)date('n', $now), 1, (int)date('Y', $now));
        $lastFull = (int)strtotime('-1 month', $curStart);
        $lastSpan = self::span(date('Y-m', $lastFull), $branchId);
        if ($lastSpan !== null && $lastSpan['end'] > $now) {
            $lastFull = (int)strtotime('-1 month', $lastFull); // `weeks` basis: the last week of that month is still running
        }
        if ($window === 'year') {
            $first = (int)mktime(0, 0, 0, 1, 1, (int)date('Y', $now));
            if ($first > $lastFull) {
                $window = 'r12'; // January: no full month in the current year yet
            }
        }
        if ($window === 'r12') {
            $first = (int)strtotime('-11 months', $lastFull);
        } elseif ($window === 'all') {
            $first = self::firstIncomeMonth($lastFull, $branchId);
        } else {
            $first = (int)mktime(0, 0, 0, 1, 1, (int)date('Y', $now));
        }
        $out = [];
        for ($ts = $first, $guard = 0; $ts <= $lastFull && $guard < 240; $guard++) {
            $out[] = date('Y-m', $ts);
            $ts = (int)strtotime('+1 month', $ts);
        }
        if ($out === []) {
            $out[] = date('Y-m', $curStart);
        }
        return $out;
    }

    /**
     * First fully elapsed calendar month with revenue inside the last 12 full months
     * (older stray entries are not «the start of the history»), or '' when there is none yet.
     */
    public static function firstFullMonthWithRevenue(?int $now = null, int $branchId = -1): string
    {
        foreach (self::months('r12', $now, $branchId) as $ym) {
            $span = self::span($ym, $branchId);
            if ($span !== null && self::revenue($span['from'], $span['end'], $branchId) > 0) {
                return $ym;
            }
        }
        return '';
    }

    /**
     * Bounds of a plan month (BudgetPeriods::monthSpan, setting `month_basis`), so the averages are taken over the
     * same months as the sheet.
     *
     * @return array{from:int,to:int,end:int,basis:string,weeks:list<array<string,mixed>>}|null
     */
    public static function span(string $ym, int $branchId = -1): ?array
    {
        return BudgetPeriods::monthSpan($ym, BudgetPeriods::basis(null, ['ym' => $ym, 'branch_id' => $branchId, 'scope' => 'analytics']));
    }

    public static function revenue(int $start, int $end, int $branchId = -1): float
    {
        return BudgetRevenue::sum($start, $end, $branchId);
    }

    /**
     * @return array{
     *   window:string,months:list<string>,months_with_revenue:int,branch_id:int,
     *   revenue_total:float,revenue_avg:float,cost_avg:float,profit_avg:float,profit_pct:float,
     *   rows:list<array<string,mixed>>
     * }
     */
    public static function compute(string $window = '', ?int $now = null, int $branchId = -1): array
    {
        if (!in_array($window, self::WINDOWS, true)) {
            $window = BudgetSettings::analyticsWindow();
        }
        return self::computeFor(self::months($window, $now, $branchId), $window, $branchId);
    }

    /**
     * Same distribution over an explicit list of calendar months (YYYY-MM).
     * Divisor = number of months with revenue (at least 1).
     *
     * @param list<string> $months
     * @return array<string,mixed> see compute()
     */
    public static function computeFor(array $months, string $window = 'custom', int $branchId = -1): array
    {
        $articles = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            if ((string)$a['kind'] === 'rev') {
                continue;
            }
            if ($branchId > 0 && (string)$a['scope'] === 'network') {
                continue;
            }
            $articles[(int)$a['id']] = $a;
        }
        $totals = array_fill_keys(array_keys($articles), 0.0);
        $revenueTotal = 0.0;
        $withRevenue = 0;
        foreach ($months as $ym) {
            if (!preg_match('/^\d{4}-\d{2}$/', (string)$ym)) {
                continue;
            }
            $span = self::span((string)$ym, $branchId);
            if ($span === null) {
                continue;
            }
            $start = $span['from'];
            $end = $span['end'];
            $rev = self::revenue($start, $end, $branchId);
            if ($rev > 0) {
                $withRevenue++;
            }
            $revenueTotal += $rev;
            foreach (BudgetFact::byArticle($articles, $start, $end, $branchId) as $aid => $sum) {
                if (isset($totals[$aid])) {
                    $totals[$aid] += $sum;
                }
            }
        }
        $divisor = max(1, $withRevenue);
        $revAvg = round($revenueTotal / $divisor, 2);
        $rows = [];
        $costAvg = 0.0;
        foreach ($articles as $aid => $a) {
            $avg = round($totals[$aid] / $divisor, 2);
            $costAvg += $avg;
            $rows[] = [
                'article_id' => $aid,
                'code' => (string)$a['code'],
                'name' => (string)$a['name'],
                'kind' => (string)$a['kind'],
                'behavior' => (string)$a['behavior'],
                'section' => (string)$a['section'],
                'scope' => (string)$a['scope'],
                'flag_mkt' => (int)$a['flag_mkt'],
                'type_id' => (int)$a['type_id'],
                'total' => round($totals[$aid], 2),
                'avg' => $avg,
                'pct' => $revAvg > 0 ? round(100.0 * $avg / $revAvg, 2) : 0.0,
            ];
        }
        $profit = round($revAvg - $costAvg, 2);
        return [
            'window' => $window,
            'months' => array_values($months),
            'months_with_revenue' => $withRevenue,
            'branch_id' => $branchId,
            'revenue_total' => round($revenueTotal, 2),
            'revenue_avg' => $revAvg,
            'cost_avg' => round($costAvg, 2),
            'profit_avg' => $profit,
            'profit_pct' => $revAvg > 0 ? round(100.0 * $profit / $revAvg, 2) : 0.0,
            'rows' => $rows,
        ];
    }

    private static function firstIncomeMonth(int $fallback, int $branchId): int
    {
        $min = BudgetRevenue::firstDt($branchId);
        if ($min < 1) {
            return $fallback;
        }
        return (int)mktime(0, 0, 0, (int)date('n', $min), 1, (int)date('Y', $min));
    }
}
