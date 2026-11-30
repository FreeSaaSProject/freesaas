<?php
declare(strict_types=1);

/**
 * Bridge between the target revenue of a month budget plan and the income plan of the same month and branch level:
 * where to open the decomposition and whether the two agree. The income plan (specialist × service) decomposes
 * the plan's revenue, so a month with a target but without a matching income plan is flagged.
 */
final class BudgetIncomeLink
{
    public const OK = 'ok';
    /** The month has a target revenue, but no income plan (or its services line is empty). */
    public const MISSING = 'missing';
    /** Both exist and differ by more than the tolerance. */
    public const DIFF = 'diff';
    /** The month has no target revenue: nothing to compare. */
    public const NONE = 'none';

    /** Money units: income plans are rounded to kopecks, the target is whole. */
    public const TOLERANCE = 1.0;

    /** Income planning of the period: the month, or its weeks with the given week selected. */
    public static function url(string $periodYm, ?string $weekStart = null, int $branchId = 0): string
    {
        $url = '/budget/income?ym=' . rawurlencode($periodYm);
        if ($weekStart !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $weekStart)) {
            $url .= '&mode=weeks&week=' . rawurlencode($weekStart);
        } else {
            $url .= '&mode=month';
        }
        if (BudgetBranch::isActive()) {
            $url .= '&branch=' . ($branchId < 0 ? 'all' : (string)$branchId);
        }
        return $url;
    }

    /**
     * @return array{ym:string,branch_id:int,status:string,plan:float,income:?float,delta:float,href:string,text:string}
     */
    public static function check(string $periodYm, int $branchId = 0): array
    {
        $plan = 0.0;
        if (BudgetPlan::ready() && BudgetPlan::hasPlan($periodYm, $branchId)) {
            $found = BudgetPlan::find($periodYm, $branchId);
            $plan = $found !== null ? (float)$found['target_revenue'] : 0.0;
        }
        $income = BudgetIncomePlansRepository::ready()
            ? BudgetIncomePlansRepository::monthServicesRevenue($periodYm, $branchId)
            : null;
        $out = [
            'ym' => $periodYm,
            'branch_id' => $branchId,
            'status' => self::NONE,
            'plan' => $plan,
            'income' => $income,
            'delta' => 0.0,
            'href' => self::url($periodYm, null, $branchId),
            'text' => '',
        ];
        if ($plan <= 0) {
            return $out;
        }
        if (!BudgetIncomeMetrics::isEnabled('services')) {
            // the services total is not planned (switched off, or its source rows are): nothing to compare
            $out['income'] = null;
            return $out;
        }
        $period = t('budget.month.' . (int)substr($periodYm, 5, 2)) . ' ' . substr($periodYm, 0, 4);
        $fmt = static fn(float $n): string => number_format($n, 0, '.', ' ');
        if ($income === null) {
            $out['status'] = self::MISSING;
            $out['text'] = t('budget.income_link.missing', ['period' => $period, 'plan' => $fmt($plan)]);
            return $out;
        }
        $out['delta'] = round($income - $plan, 2);
        if (abs($out['delta']) > self::TOLERANCE) {
            $out['status'] = self::DIFF;
            $out['text'] = t('budget.income_link.diff', [
                'period' => $period,
                'plan' => $fmt($plan),
                'income' => $fmt($income),
                'delta' => ($out['delta'] > 0 ? '+' : '−') . $fmt(abs($out['delta'])),
            ]);
            return $out;
        }
        $out['status'] = self::OK;
        return $out;
    }

    /** @param array<string,mixed> $check result of check() */
    public static function isProblem(array $check): bool
    {
        return in_array((string)($check['status'] ?? ''), [self::MISSING, self::DIFF], true);
    }
}
