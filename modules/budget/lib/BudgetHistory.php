<?php
declare(strict_types=1);

/**
 * History of month plans: for every month of a year the plan (target revenue + article lines) with what really
 * happened — fact revenue, the planned and the actual cost per article, and how many times the plan was edited.
 * Past plans are read-only (see BudgetPlan::guard()). Year, month and week scales are the same matrix
 * (BudgetSheet::matrix) with different columns.
 *
 * Period row (one per column, `periods[]` / `months[]`): ym (month or week start), state, has_plan, variant, note,
 * dt_update, target, pct_sum, income, plan (Σ planned cost), fact (Σ actual cost), unallocated (operating expenses no
 * article covers, 0 for a future column), plan_base, revisions,
 * cells[article_id] = {plan, fact, plan_pct, fact_pct}, span_from, span_to (Y-m-d), income_check (always []),
 * branch_id.
 *
 * `$branchId`: -1 all branches (read only), 0 network level, >0 a branch.
 */
final class BudgetHistory
{
    /** @return list<int> years that have a plan, newest first */
    public static function years(int $branchId = 0): array
    {
        $out = [];
        foreach (BudgetPlan::plannedMonths($branchId) as $ym) {
            $out[(int)substr($ym, 0, 4)] = true;
        }
        $out[(int)date('Y')] = true;
        $years = array_keys($out);
        rsort($years);
        return array_values($years);
    }

    /**
     * @return array{
     *   year:int,
     *   branch_id:int,
     *   months:list<array<string,mixed>>,
     *   columns:list<array<string,mixed>>,
     *   total_from:string,
     *   total_to:string,
     *   articles:list<array<string,mixed>>,
     *   totals:array<string,float>,
     *   sheet:list<array<string,mixed>>,
     *   blocks:array{html:list<string>,data:array<string,mixed>,meta:list<array<string,mixed>>,totals:list<array<string,mixed>>}
     * }
     */
    public static function year(int $year, int $branchId = 0): array
    {
        $articles = self::articles($branchId);
        $cost = self::costArticles($articles);
        $revisions = self::revisions($branchId);
        $months = [];
        $descs = [];
        for ($m = 1; $m <= 12; $m++) {
            $ym = sprintf('%04d-%02d', $year, $m);
            [$row, $desc] = self::monthRow($ym, $branchId, $revisions);
            $months[] = $row;
            $descs[] = $desc;
        }
        self::fill('year', $months, $descs, $articles, $branchId, ['year' => $year]);

        $totals = ['target' => 0.0, 'income' => 0.0, 'plan' => 0.0, 'fact' => 0.0, 'plan_year' => 0.0, 'unallocated' => 0.0];
        $artTotals = [];
        foreach ($cost as $a) {
            $artTotals[(int)$a['id']] = ['plan' => 0.0, 'fact' => 0.0];
        }
        $columns = [];
        foreach ($months as $row) {
            $future = (string)$row['state'] === BudgetPlan::STATE_FUTURE;
            $totals['target'] += (float)$row['target'];
            $totals['income'] += (float)$row['income'];
            $totals['plan_year'] += (float)$row['plan'];
            if (!$future) {
                $totals['plan'] += (float)$row['plan'];
                $totals['fact'] += (float)$row['fact'];
                $totals['unallocated'] += (float)($row['unallocated'] ?? 0.0);
                foreach ($row['cells'] as $aid => $c) {
                    if (isset($artTotals[$aid])) {
                        $artTotals[$aid]['plan'] += (float)$c['plan'];
                        $artTotals[$aid]['fact'] += (float)($c['fact'] ?? 0.0);
                    }
                }
            }
            $columns[] = self::monthColumn((string)$row['ym'], $row);
        }
        $outArticles = [];
        foreach ($cost as $a) {
            $outArticles[] = [
                'id' => (int)$a['id'],
                'code' => (string)$a['code'],
                'name' => (string)$a['name'],
                'section' => BudgetSheet::sectionOf($a),
                'plan' => round($artTotals[(int)$a['id']]['plan'], 2),
                'fact' => round($artTotals[(int)$a['id']]['fact'], 2),
            ];
        }
        foreach ($totals as $k => $v) {
            $totals[$k] = round($v, 2);
        }
        $froms = array_filter(array_column($months, 'span_from'));
        $tos = array_filter(array_column($months, 'span_to'));
        $from = $froms !== [] ? min($froms) : '';
        $to = $tos !== [] ? max($tos) : '';
        return [
            'year' => $year,
            'branch_id' => $branchId,
            'months' => $months,
            'columns' => $columns,
            'total_from' => $from,
            'total_to' => $to,
            'articles' => $outArticles,
            'totals' => $totals,
            'sheet' => BudgetSheet::matrix($months, $articles, $branchId, 'year'),
            'blocks' => BudgetSheet::blocks([
                'scope' => 'year',
                'mode' => 'year',
                'ym' => '',
                'from' => $from,
                'to' => $to,
                'branch_id' => $branchId,
                'can_edit' => self::canEdit($branchId),
                'columns' => array_column($months, 'ym'),
            ]),
        ];
    }

    /**
     * Scale «month»: the same matrix as the year, with one column.
     *
     * @return array{
     *   scale:string,
     *   branch_id:int,
     *   columns:list<array<string,mixed>>,
     *   periods:list<array<string,mixed>>,
     *   sheet:list<array<string,mixed>>,
     *   plan_revenue:float,
     *   fact_revenue:float,
     *   income_check:array<string,mixed>,
     *   blocks:array{html:list<string>,data:array<string,mixed>,meta:list<array<string,mixed>>,totals:list<array<string,mixed>>}
     * }
     */
    public static function month(string $ym, int $branchId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = date('Y-m');
        }
        $articles = self::articles($branchId);
        [$row, $desc] = self::monthRow($ym, $branchId, self::revisions($branchId));
        $months = [$row];
        self::fill('month', $months, [$desc], $articles, $branchId, ['ym' => $ym]);
        $row = $months[0];
        return [
            'scale' => 'month',
            'branch_id' => $branchId,
            'columns' => [self::monthColumn($ym, $row, true)],
            'periods' => $months,
            'sheet' => BudgetSheet::matrix($months, $articles, $branchId, 'month'),
            'plan_revenue' => (float)$row['target'],
            'fact_revenue' => (float)$row['income'],
            'unallocated' => (float)($row['unallocated'] ?? 0.0),
            'income_check' => [],
            'blocks' => BudgetSheet::blocks([
                'scope' => 'month',
                'mode' => 'month',
                'ym' => $ym,
                'from' => (string)$row['span_from'],
                'to' => (string)$row['span_to'],
                'branch_id' => $branchId,
                'can_edit' => self::canEdit($branchId),
                'columns' => [$ym],
            ]),
        ];
    }

    /**
     * Scale «weeks»: the same matrix with a column per week of the plan month (BudgetPeriods::weeksInMonth: Monday
     * weeks clipped to the calendar month, or whole weeks by the Thursday rule — setting `month_basis`). The month's plan
     * (revenue and amounts) is split between its weeks by setting `week_split` (`days`: by the days of the week that
     * belong to the month; `equal`); every week is measured on its own income.
     *
     * @return array{
     *   scale:string,
     *   branch_id:int,
     *   columns:list<array<string,mixed>>,
     *   periods:list<array<string,mixed>>,
     *   sheet:list<array<string,mixed>>,
     *   plan_revenue:float,
     *   fact_revenue:float,
     *   income_check:array<string,mixed>,
     *   blocks:array{html:list<string>,data:array<string,mixed>,meta:list<array<string,mixed>>,totals:list<array<string,mixed>>}
     * }
     */
    public static function weeks(string $ym, int $branchId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = date('Y-m');
        }
        $articles = self::articles($branchId);
        $plan = BudgetPlan::find($ym, $branchId);
        $hasPlan = self::hasLines($plan);
        $target = $hasPlan ? (float)$plan['target_revenue'] : 0.0;
        $lines = $hasPlan ? (array)$plan['lines'] : [];
        $pctSum = 0.0;
        foreach ($lines as $ln) {
            $pctSum += (float)$ln['pct'];
        }
        $meta = BudgetPeriods::weeksInMonth($ym, BudgetPeriods::basis(null, ['ym' => $ym, 'branch_id' => $branchId]));
        $layout = BudgetSheet::layout('weeks', $articles);
        $equal = $layout['week_split'] === 'equal';
        $daySum = 0;
        foreach ($meta as $w) {
            $daySum += (int)$w['days'];
        }
        $n = max(1, count($meta));
        $now = time();
        $periods = [];
        $descs = [];
        $columns = [];
        $factRev = 0.0;
        foreach ($meta as $w) {
            // a border week clipped to the month (`calendar` basis) is measured on its in-month days only
            $ws = (string)$w['week_start'];
            $wf = date('Y-m-d', (int)$w['from']);
            $we = date('Y-m-d', (int)$w['to']);
            $state = $now >= (int)$w['end'] ? BudgetPlan::STATE_PAST : ($now >= (int)$w['from'] ? BudgetPlan::STATE_CURRENT : BudgetPlan::STATE_FUTURE);
            $share = $equal || $daySum < 1 ? 1.0 / $n : (float)$w['days'] / $daySum;
            $income = 0.0;
            if ($state !== BudgetPlan::STATE_FUTURE) {
                $income = BudgetRevenue::sum((int)$w['from'], (int)$w['end'], $branchId);
            }
            $wTarget = round($target * $share, 2);
            $periods[] = [
                'ym' => $ws,
                'state' => $state,
                'has_plan' => $hasPlan,
                'variant' => $hasPlan ? (string)$plan['variant'] : '',
                'note' => $hasPlan ? (string)$plan['note'] : '',
                'dt_update' => $hasPlan ? (int)$plan['dt_update'] : 0,
                'target' => $wTarget,
                'pct_sum' => $pctSum,
                'income' => $income,
                'plan' => 0.0,
                'fact' => 0.0,
                'plan_base' => $wTarget,
                'revisions' => 0,
                'cells' => [],
                'span_from' => $wf,
                'span_to' => $we,
                'income_check' => [],
                'branch_id' => $branchId,
            ];
            $descs[] = [
                'key' => $ws,
                'from' => $wf,
                'to' => $we,
                'state' => $state,
                'target' => $wTarget,
                'has_plan' => $hasPlan,
                'lines' => $lines,
                'share' => $share,
                'income' => $income,
            ];
            $factRev += $income;
            $columns[] = [
                'key' => $ws,
                'label' => date('d.m', (int)strtotime($wf)) . '–' . date('d.m', (int)strtotime($we)),
                'state' => $state,
                'anchor' => 'week-' . $ws,
                'from' => $wf,
                'to' => $we,
            ];
        }
        self::fill('weeks', $periods, $descs, $articles, $branchId, ['ym' => $ym]);
        $from = $columns !== [] ? (string)$columns[0]['from'] : '';
        $to = $columns !== [] ? (string)$columns[count($columns) - 1]['to'] : '';
        return [
            'scale' => 'weeks',
            'branch_id' => $branchId,
            'columns' => $columns,
            'periods' => $periods,
            'sheet' => BudgetSheet::matrix($periods, $articles, $branchId, 'weeks'),
            'plan_revenue' => $target,
            'fact_revenue' => round($factRev, 2),
            'unallocated' => round((float)array_sum(array_column($periods, 'unallocated')), 2),
            'income_check' => [],
            'blocks' => BudgetSheet::blocks([
                'scope' => 'weeks',
                'mode' => 'weeks',
                'ym' => $ym,
                'from' => $from,
                'to' => $to,
                'branch_id' => $branchId,
                'can_edit' => self::canEdit($branchId),
                'columns' => array_column($columns, 'key'),
            ]),
        ];
    }

    // ------------------------------------------------------------------ internals

    /**
     * Enabled articles visible at the branch level (network-only articles are hidden for a branch).
     *
     * @return list<array<string,mixed>>
     */
    private static function articles(int $branchId): array
    {
        return BudgetSheet::articlesFor(BudgetArticlesRepository::listAll(true), $branchId);
    }

    /**
     * @param list<array<string,mixed>> $articles
     * @return list<array<string,mixed>>
     */
    private static function costArticles(array $articles): array
    {
        $cost = [];
        foreach ($articles as $a) {
            if ((string)$a['kind'] !== 'rev') {
                $cost[] = $a;
            }
        }
        return $cost;
    }

    /** @return array<string,int> */
    private static function revisions(int $branchId): array
    {
        // revisions belong to one plan owner; the «all branches» view has none of its own
        return $branchId >= 0 ? BudgetPlan::revisionCounts($branchId) : [];
    }

    private static function canEdit(int $branchId): bool
    {
        return Auth::can('budget.edit') && BudgetBranch::canWrite($branchId);
    }

    /** @param array<string,mixed>|null $plan */
    private static function hasLines(?array $plan): bool
    {
        if ($plan === null) {
            return false;
        }
        foreach ((array)($plan['lines'] ?? []) as $ln) {
            if ((float)($ln['pct'] ?? 0) > 0 || (float)($ln['amount'] ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    private static function ts(string $date, int $plusDays = 0): int
    {
        $mod = $plusDays !== 0 ? ' +' . $plusDays . ' days' : '';
        return (int)strtotime($date . ' 00:00:00' . $mod);
    }

    /**
     * One month as a period of the matrix (without cells) and its column descriptor for BudgetSheet::cells().
     *
     * @param array<string,int> $revisions
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private static function monthRow(string $ym, int $branchId, array $revisions): array
    {
        $plan = BudgetPlan::find($ym, $branchId);
        $hasPlan = self::hasLines($plan);
        $state = BudgetPlan::state($ym, null, $branchId);
        $span = BudgetPeriods::monthSpan($ym, BudgetPeriods::basis(null, ['ym' => $ym, 'branch_id' => $branchId]));
        $from = $span !== null ? date('Y-m-d', $span['from']) : '';
        $to = $span !== null ? date('Y-m-d', $span['to']) : '';
        $target = $hasPlan ? (float)$plan['target_revenue'] : 0.0;
        $lines = $hasPlan ? (array)$plan['lines'] : [];
        $pctSum = 0.0;
        foreach ($lines as $ln) {
            $pctSum += (float)$ln['pct'];
        }
        $income = 0.0;
        if ($state !== BudgetPlan::STATE_FUTURE && $span !== null) {
            $income = BudgetRevenue::sum($span['from'], $span['end'], $branchId);
        }
        $row = [
            'ym' => $ym,
            'state' => $state,
            'has_plan' => $hasPlan,
            'variant' => $hasPlan ? (string)$plan['variant'] : '',
            'note' => $hasPlan ? (string)$plan['note'] : '',
            'dt_update' => $hasPlan ? (int)$plan['dt_update'] : 0,
            'target' => $target,
            'pct_sum' => $pctSum,
            'income' => $income,
            'plan' => 0.0,
            'fact' => 0.0,
            'plan_base' => $target,
            'revisions' => (int)($revisions[$ym] ?? 0),
            'cells' => [],
            'span_from' => $from,
            'span_to' => $to,
            'income_check' => [],
            'branch_id' => $branchId,
        ];
        $desc = [
            'key' => $ym,
            'from' => $from,
            'to' => $to,
            'state' => $state,
            'target' => $target,
            'has_plan' => $hasPlan,
            'lines' => $lines,
            'share' => 1.0,
            'income' => $income,
        ];
        return [$row, $desc];
    }

    /**
     * Calculates the cells of all columns at once (BudgetSheet::cells) and writes them into the period rows.
     *
     * @param list<array<string,mixed>> $rows
     * @param list<array<string,mixed>> $descs
     * @param list<array<string,mixed>> $articles
     * @param array<string,mixed> $ctx
     */
    private static function fill(string $scope, array &$rows, array $descs, array $articles, int $branchId, array $ctx): void
    {
        $res = BudgetSheet::cells($scope, $descs, $articles, $branchId, $ctx);
        $unallocatedOn = (string)BudgetSettings::get('unallocated_row', ['scope' => $scope, 'branch_id' => $branchId]) !== 'off';
        $isRev = [];
        foreach ($articles as $a) {
            $isRev[(int)$a['id']] = (string)$a['kind'] === 'rev';
        }
        foreach ($rows as $i => $row) {
            $key = (string)$descs[$i]['key'];
            $cells = [];
            $plan = 0.0;
            $fact = 0.0;
            foreach ($res['cells'] as $aid => $byCol) {
                $c = $byCol[$key] ?? null;
                if (!is_array($c)) {
                    continue;
                }
                $aid = (int)$aid;
                $cells[$aid] = [
                    'plan_pct' => (float)($c['plan_pct'] ?? 0.0),
                    'plan' => (float)($c['plan'] ?? 0.0),
                    'fact' => isset($c['fact']) ? (float)$c['fact'] : null,
                    'fact_pct' => isset($c['fact_pct']) ? (float)$c['fact_pct'] : null,
                ];
                if (isset($c['href']) && (string)$c['href'] !== '') {
                    $cells[$aid]['href'] = (string)$c['href'];
                }
                if (empty($isRev[$aid])) {
                    $plan += $cells[$aid]['plan'];
                    $fact += (float)($cells[$aid]['fact'] ?? 0.0);
                }
            }
            $rows[$i]['cells'] = $cells;
            $rows[$i]['plan'] = round($plan, 2);
            $rows[$i]['fact'] = round($fact, 2);
            // operating expenses no article covers (sheet row «unallocated»); 0 for a future column
            $unallocated = 0.0;
            if ($unallocatedOn && (string)$row['state'] !== BudgetPlan::STATE_FUTURE) {
                $fromTs = self::ts((string)$descs[$i]['from']);
                $toTs = self::ts((string)$descs[$i]['to'], 1);
                if ($fromTs > 0 && $toTs > $fromTs) {
                    $unallocated = BudgetFact::unallocated($fromTs, $toTs, $branchId);
                }
            }
            $rows[$i]['unallocated'] = $unallocated;
            if (isset($res['income_base'][$key])) {
                $rows[$i]['plan_base'] = (float)$res['income_base'][$key];
            }
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function monthColumn(string $ym, array $row, bool $withYear = false): array
    {
        $label = t('budget.month.' . (int)substr($ym, 5, 2));
        return [
            'key' => $ym,
            'label' => $withYear ? $label . ' ' . substr($ym, 0, 4) : $label,
            'state' => (string)$row['state'],
            'anchor' => '',
            'from' => (string)$row['span_from'],
            'to' => (string)$row['span_to'],
        ];
    }
}
