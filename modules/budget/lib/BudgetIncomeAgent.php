<?php
declare(strict_types=1);

/**
 * Plain handlers of the income planning for agent ops and the JSON branch of /budget/income.
 * Every handler returns `['ok' => bool, …, 'http' => int]`; errors carry `error` (translated message).
 */
final class BudgetIncomeAgent
{
    /**
     * Month view: plan (findMonth), plan lines, facts (collectMonth), metric catalog, check against the budget target.
     *
     * @return array<string,mixed>
     */
    public static function get(string $ym, int $branchId = 0): array
    {
        if (!BudgetIncomePlansRepository::ready()) {
            return self::fail(t('budget.err.no_table'), 503);
        }
        $ym = self::ym($ym);
        $plan = BudgetIncomePlansRepository::findMonth($ym, $branchId);
        return [
            'ok' => true,
            'period_ym' => $ym,
            'branch_id' => $branchId,
            'branch_label' => BudgetBranch::label($branchId),
            'can_write' => BudgetBranch::canWrite($branchId),
            'plan' => $plan,
            'plan_lines' => is_array($plan['lines'] ?? null) ? $plan['lines'] : [],
            'facts' => BudgetIncomeFacts::collectMonth($ym, $branchId),
            'metrics' => BudgetIncomeMetrics::describe(),
            'disabled_metrics' => BudgetIncomeMetrics::disabledList(),
            'income_settings' => self::incomeSettings(),
            'link' => BudgetIncomeLink::check($ym, $branchId),
            'http' => 200,
        ];
    }

    /**
     * What the planning is configured to plan (settings `income_*`): agents read it together with `disabled_metrics`.
     *
     * @return array{income_metrics_off:list<string>,income_staff_detail:string,income_goods_detail:string}
     */
    public static function incomeSettings(): array
    {
        return [
            'income_metrics_off' => BudgetSettings::incomeMetricsOff(),
            'income_staff_detail' => BudgetIncomeMetrics::staffDetail(),
            'income_goods_detail' => BudgetIncomeMetrics::goodsDetail(),
        ];
    }

    /**
     * Weeks view: weekMatrix of the month and the effective lines of the selected week.
     *
     * @return array<string,mixed>
     */
    public static function weeks(string $ym, int $branchId = 0, ?string $week = null): array
    {
        if (!BudgetIncomePlansRepository::ready()) {
            return self::fail(t('budget.err.no_table'), 503);
        }
        $ym = self::ym($ym);
        $week = BudgetPeriods::weekStart($week !== null && $week !== '' ? $week : $ym . '-01');
        return [
            'ok' => true,
            'period_ym' => $ym,
            'branch_id' => $branchId,
            'week' => $week,
            'can_write' => BudgetBranch::canWrite($branchId),
            'matrix' => BudgetIncomePlansRepository::weekMatrix($ym, $branchId),
            'plan_lines' => BudgetIncomePlansRepository::effectiveLines($ym, 'weeks', $week, $branchId),
            'disabled_metrics' => BudgetIncomeMetrics::disabledList(),
            'income_settings' => self::incomeSettings(),
            'link' => BudgetIncomeLink::check($ym, $branchId),
            'http' => 200,
        ];
    }

    /**
     * Write the income plan of a branch level. Input modes:
     *   autofill=1 [base=prev_month|prev_year, uplift_pct, empty_only=1]   fill from a past month
     *   metric_id + plan_amount (amount) [+ plan_count] [mode=weeks&week=Y-m-d]   one cell; a week cell is a cell of
     *     the plan month `ym` (with month_basis=calendar a border week has its own clipped copy in each month)
     *   lines: list<{metric_id,plan_amount,plan_count,plan_value}> or {metric_id: {...}|amount} [+ note]   whole month
     *     merge=1: the saved month is the base — lines / fields not sent and the note (when absent) are kept
     *   purge=1   drop the month plan of the level with its weeks (`budget.income.saved` with the remaining sums)
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public static function save(string $ym, int $branchId, array $in): array
    {
        if (!BudgetIncomePlansRepository::ready()) {
            return self::fail(t('budget.err.no_table'), 503);
        }
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            return self::fail(t('budget.plan.err.month'), 400);
        }
        if ($branchId < 0) {
            return self::fail(t('budget.plan.err.branch'), 400);
        }
        if (!BudgetBranch::canWrite($branchId)) {
            return self::fail(t('budget.branch.err.forbidden'), 403);
        }
        $mode = (string)($in['mode'] ?? 'month') === 'weeks' ? 'weeks' : 'month';
        $week = BudgetPeriods::weekStart(isset($in['week']) && (string)$in['week'] !== '' ? (string)$in['week'] : $ym . '-01');
        try {
            if (!empty($in['purge'])) {
                BudgetIncomePlansRepository::purgeMonth($ym, $branchId);
                EventBus::emit('budget.income.saved', [
                    'ym' => $ym,
                    'branch_id' => $branchId,
                    'by_staff' => [],
                    'by_staff_all' => BudgetIncomePlansRepository::byStaff($ym, BudgetBranch::ALL),
                ]);
                return [
                    'ok' => true,
                    'action' => 'purge',
                    'period_ym' => $ym,
                    'branch_id' => $branchId,
                    'plan' => null,
                    'link' => BudgetIncomeLink::check($ym, $branchId),
                    'http' => 200,
                ];
            }
            if (!empty($in['autofill'])) {
                $result = BudgetIncomeAutofill::run($ym, [
                    'base' => (string)($in['base'] ?? 'prev_month'),
                    'uplift_pct' => self::num($in['uplift_pct'] ?? 0),
                    'empty_only' => !isset($in['empty_only']) || !empty($in['empty_only']),
                ], $branchId);
                return $result + ['action' => 'autofill', 'link' => BudgetIncomeLink::check($ym, $branchId), 'http' => 200];
            }
            $metricId = trim((string)($in['metric_id'] ?? ''));
            if ($metricId !== '') {
                $amount = self::num($in['plan_amount'] ?? $in['amount'] ?? 0);
                $count = isset($in['plan_count']) && (string)$in['plan_count'] !== '' ? self::num($in['plan_count']) : null;
                if ($mode === 'weeks') {
                    // the week copy belongs to `ym` (a border week has one clipped copy per month with month_basis=calendar)
                    BudgetIncomePlansRepository::applyWeekLineEdit($week, $metricId, $amount, $count, $branchId, $ym);
                } else {
                    BudgetIncomePlansRepository::applyMonthLineEdit($ym, $metricId, $amount, $count, $branchId);
                }
                return [
                    'ok' => true,
                    'action' => 'cell',
                    'period_ym' => $ym,
                    'branch_id' => $branchId,
                    'mode' => $mode,
                    'week' => $mode === 'weeks' ? $week : null,
                    'plan' => BudgetIncomePlansRepository::findMonth($ym, $branchId),
                    'plan_lines' => BudgetIncomePlansRepository::effectiveLines($ym, $mode, $week, $branchId),
                    'link' => BudgetIncomeLink::check($ym, $branchId),
                    'http' => 200,
                ];
            }
            $raw = is_array($in['lines'] ?? null) ? $in['lines'] : [];
            $note = (string)($in['note'] ?? '');
            if (!empty($in['merge'])) {
                $current = BudgetIncomePlansRepository::findMonth($ym, $branchId);
                $raw = self::mergeLines(is_array($current['lines'] ?? null) ? $current['lines'] : [], $raw);
                if (!array_key_exists('note', $in)) {
                    $note = (string)($current['note'] ?? '');
                }
            }
            $plan = BudgetIncomePlansRepository::saveMonth(
                $ym,
                self::lines($raw),
                mb_substr(trim($note), 0, 1000),
                true,
                $branchId
            );
            return [
                'ok' => true,
                'action' => 'lines',
                'period_ym' => $ym,
                'branch_id' => $branchId,
                'plan' => $plan,
                'link' => BudgetIncomeLink::check($ym, $branchId),
                'http' => 200,
            ];
        } catch (InvalidArgumentException $e) {
            return self::fail($e->getMessage(), 400);
        } catch (Throwable $e) {
            return self::fail($e->getMessage(), 500);
        }
    }

    /**
     * @param array<int|string,mixed> $raw
     * @return list<array{metric_id:string,plan_amount:float,plan_value:float,plan_count:float}>
     */
    private static function lines(array $raw): array
    {
        $out = [];
        foreach ($raw as $key => $ln) {
            if (is_array($ln)) {
                $mid = trim((string)($ln['metric_id'] ?? (is_string($key) ? $key : '')));
                $amount = self::num($ln['plan_amount'] ?? $ln['amount'] ?? $ln['plan_value'] ?? 0);
                $value = self::num($ln['plan_value'] ?? $amount);
                $count = self::num($ln['plan_count'] ?? $ln['count'] ?? 0);
            } else {
                $mid = is_string($key) ? trim($key) : '';
                $amount = self::num($ln);
                $value = $amount;
                $count = 0.0;
            }
            if ($mid !== '') {
                $out[] = ['metric_id' => $mid, 'plan_amount' => $amount, 'plan_value' => $value, 'plan_count' => $count];
            }
        }
        return $out;
    }

    /**
     * Saved lines overridden by the sent ones, field by field; a new line with nothing in it is skipped.
     *
     * @param array<string,array<string,mixed>> $saved
     * @param array<int|string,mixed> $raw
     * @return array<string,array{plan_amount:float,plan_count:float}>
     */
    private static function mergeLines(array $saved, array $raw): array
    {
        $out = [];
        foreach ($saved as $mid => $ln) {
            $out[(string)$mid] = ['plan_amount' => (float)($ln['plan_amount'] ?? 0), 'plan_count' => (float)($ln['plan_count'] ?? 0)];
        }
        $field = static function ($v): ?float {
            return $v === null || (is_string($v) && trim($v) === '') ? null : self::num($v);
        };
        foreach ($raw as $key => $ln) {
            $mid = trim(is_array($ln) ? (string)($ln['metric_id'] ?? (is_string($key) ? $key : '')) : (is_string($key) ? $key : ''));
            if ($mid === '') {
                continue;
            }
            $amount = $field(is_array($ln) ? ($ln['plan_amount'] ?? $ln['amount'] ?? null) : $ln);
            $count = $field(is_array($ln) ? ($ln['plan_count'] ?? $ln['count'] ?? null) : null);
            if (!isset($out[$mid]) && (float)$amount == 0.0 && (float)$count == 0.0) {
                continue;
            }
            $out[$mid] = [
                'plan_amount' => $amount ?? (float)($out[$mid]['plan_amount'] ?? 0),
                'plan_count' => $count ?? (float)($out[$mid]['plan_count'] ?? 0),
            ];
        }
        return $out;
    }

    private static function ym(string $ym): string
    {
        return preg_match('/^\d{4}-\d{2}$/', $ym) ? $ym : date('Y-m');
    }

    /** @param mixed $raw */
    private static function num($raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float)$raw;
        }
        $s = str_replace([',', ' '], ['.', ''], trim(is_scalar($raw) ? (string)$raw : ''));
        return is_numeric($s) ? (float)$s : 0.0;
    }

    /** @return array{ok:false,error:string,http:int} */
    private static function fail(string $error, int $http): array
    {
        return ['ok' => false, 'error' => $error, 'http' => $http];
    }
}
