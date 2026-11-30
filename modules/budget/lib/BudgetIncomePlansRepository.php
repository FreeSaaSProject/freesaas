<?php
declare(strict_types=1);

/**
 * Income plans per branch level: the month plan is the source of truth, week grains are day-weighted shares of it
 * (a past week keeps what it had). Lines are metric ids of BudgetIncomeMetrics; the specialist × service lines
 * (`sg:{user}:{good}`) rebuild the derived totals (`staff:*`, `good:*`, `services`, `staff_load`, …).
 * Branch -1 (all levels) is read only: the plans of every level summed.
 *
 * Weeks follow the plan month basis (BudgetPeriods, setting `month_basis`). Week rows are keyed by
 * (GRAIN=week, PERIOD_YM = the plan month, WEEK_START): with `calendar` a border week (e.g. 28.05–03.06) is
 * owned by both months as two clipped copies that cover only the in-month days; with `weeks` a week belongs to
 * the month of its Thursday and covers its whole span.
 */
final class BudgetIncomePlansRepository
{
    /** Line ids rebuilt from the `sg:*` lines on every save. */
    private const DERIVED_FROM_SG = ['services', 'staff_load', 'revenue_by_dir', 'avg_check'];

    private const NO_WEEK = '1000-01-01';

    public static function ready(): bool
    {
        return Database::tableExists('base_budget_income_plans')
            && Database::tableExists('base_budget_income_plan_lines')
            && Database::columnExists('base_budget_income_plans', 'ID_BRANCH');
    }

    /**
     * @return array{id:int,grain:string,period_ym:string,week_start:?string,branch_id:int,note:string,dt_update:int,
     *   lines:array<string,array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>,branches?:list<int>}|null
     */
    public static function findMonth(string $periodYm, int $branchId = 0): ?array
    {
        return self::find('month', $periodYm, null, $branchId);
    }

    /**
     * Week plan of a plan month. `$ym` = the month that owns the copy (needed for a border week with `calendar`;
     * absent: the month of the week's Thursday).
     *
     * @return array<string,mixed>|null same shape as findMonth()
     */
    public static function findWeek(string $weekStart, int $branchId = 0, ?string $ym = null): ?array
    {
        $weekStart = BudgetPeriods::weekStart($weekStart);
        return self::find('week', self::resolveWeekYm($weekStart, $ym, $branchId, false), $weekStart, $branchId);
    }

    /**
     * Weeks of a plan month under the month basis in force for the level (from / to = Y-m-d clipped bounds).
     *
     * @return list<array{week_start:string,days:int,from:string,to:string}>
     */
    public static function monthWeeks(string $periodYm, int $branchId = 0): array
    {
        $out = [];
        foreach (BudgetPeriods::weeksInMonth($periodYm, BudgetPeriods::basis(null, ['ym' => $periodYm, 'branch_id' => $branchId])) as $w) {
            $out[] = [
                'week_start' => (string)$w['week_start'],
                'days' => (int)$w['days'],
                'from' => date('Y-m-d', (int)$w['from']),
                'to' => date('Y-m-d', (int)$w['to']),
            ];
        }
        return $out;
    }

    /**
     * Month revenue of the income plan: the specialist × service total (metric `services`).
     * Null when the month has no income plan yet, so callers fall back to the averaged history.
     */
    public static function monthServicesRevenue(string $periodYm, int $branchId = 0): ?float
    {
        $month = self::findMonth($periodYm, $branchId);
        if ($month === null || !isset($month['lines']['services'])) {
            return null;
        }
        $amount = (float)$month['lines']['services']['plan_amount'];
        return $amount > 0 ? round($amount, 2) : null;
    }

    /**
     * Base revenue of the scenarios: the income plan of the month, else the averaged history.
     *
     * @param array<string,mixed> $an result of BudgetAnalytics::compute()
     * @return array{revenue:float,source:string} source: income|avg
     */
    public static function baseRevenue(string $periodYm, array $an, int $branchId = 0): array
    {
        $income = self::ready() ? self::monthServicesRevenue($periodYm, $branchId) : null;
        if ($income !== null) {
            return ['revenue' => $income, 'source' => 'income'];
        }
        return ['revenue' => (float)($an['revenue_avg'] ?? 0), 'source' => 'avg'];
    }

    /**
     * Plan sums of the specialists in a month: user id => amount of the `staff:{id}` lines (branch -1 = every level).
     *
     * @return array<int,float>
     */
    public static function byStaff(string $periodYm, int $branchId = 0): array
    {
        $month = self::findMonth($periodYm, $branchId);
        $out = [];
        foreach ($month['lines'] ?? [] as $mid => $ln) {
            if (preg_match('/^staff:(\d+)$/', (string)$mid, $m) && (int)$m[1] > 0) {
                $out[(int)$m[1]] = round((float)$ln['plan_amount'], 2);
            }
        }
        ksort($out);
        return $out;
    }

    /**
     * Every week of the month: effective plan and fact per metric, per specialist (with nested specialist × service
     * rows) and per service.
     *
     * Row: metric_id, label, kind (metric|staff|sg|good), has_amount, has_count, editable, derived, branch_scoped,
     * active, user_id, good_id, status_name, shifts, parent_staff (sg rows: `staff:{uid}`),
     * cells{week_start: {plan, plan_count, fact, fact_count, fact_available}},
     * plan_amount, fact_amount, plan_count, fact_count, delta_amount (sums over the weeks).
     *
     * @return array{period_ym:string,branch_id:int,weeks:list<array{week_start:string,label:string,days:int,from:string,to:string}>,
     *   metric_rows:list<array<string,mixed>>,staff_rows:list<array<string,mixed>>,good_rows:list<array<string,mixed>>}
     */
    public static function weekMatrix(string $periodYm, int $branchId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            $periodYm = date('Y-m');
        }
        $weeks = [];
        foreach (self::monthWeeks($periodYm, $branchId) as $w) {
            $ws = $w['week_start'];
            $weeks[] = [
                'week_start' => $ws,
                'label' => date('d.m', (int)strtotime($w['from'])) . '–' . date('d.m', (int)strtotime($w['to'])),
                'days' => $w['days'],
                'from' => $w['from'],
                'to' => $w['to'],
            ];
        }

        $catalog = [];
        foreach (BudgetIncomeMetrics::catalog() as $m) {
            if ($m['plannable']) {
                $catalog[$m['id']] = $m;
            }
        }
        /** @var array<string,array<string,mixed>> $meta */
        $meta = [];
        foreach ($catalog as $mid => $m) {
            $meta[$mid] = [
                'name' => t($m['label_key']),
                'kind' => 'metric',
                'has_amount' => $m['has_amount'],
                'has_count' => $m['has_count'],
                'editable' => $m['editable'],
                'derived' => $m['derived'],
                'branch_scoped' => $m['branch_scoped'],
                'active' => $m['active'],
            ];
        }
        $cell = static function (array $pl, float $fact, float $factCount, bool $avail): array {
            return [
                'plan' => (float)($pl['plan_amount'] ?? 0),
                'plan_count' => (float)($pl['plan_count'] ?? 0),
                'fact' => $fact,
                'fact_count' => $factCount,
                'fact_available' => $avail,
            ];
        };
        $none = ['plan_amount' => 0, 'plan_count' => 0];

        /** @var array<string,array<string,array<string,mixed>>> $byWeek */
        $byWeek = [];
        $planned = [];
        foreach ($weeks as $w) {
            $ws = $w['week_start'];
            $plans = self::effectiveLines($periodYm, 'weeks', $ws, $branchId);
            $facts = BudgetIncomeFacts::collectWeek($ws, $branchId, $periodYm);
            $cells = [];
            foreach ($plans as $mid => $pl) {
                if ((float)$pl['plan_amount'] != 0.0 || (float)$pl['plan_count'] != 0.0) {
                    $planned[$mid] = true;
                }
            }
            foreach ($facts['metrics'] as $mid => $f) {
                $avail = !empty($f['available']);
                $cells[$mid] = $cell($plans[$mid] ?? $none, $avail ? (float)$f['amount'] : 0.0, $avail ? (float)$f['count'] : 0.0, $avail);
            }
            foreach ($plans as $mid => $pl) {
                if (!isset($cells[$mid])) {
                    $cells[$mid] = $cell($pl, 0.0, 0.0, false);
                }
            }
            foreach ($facts['staff'] as $s) {
                $uid = (int)($s['user_id'] ?? 0);
                $mid = (string)($s['metric_id'] ?? ('staff:' . $uid));
                if (!isset($meta[$mid])) {
                    $meta[$mid] = [
                        'name' => (string)($s['name'] ?? $mid),
                        'kind' => 'staff',
                        'user_id' => $uid,
                        'status_name' => (string)($s['status_name'] ?? ''),
                        'shifts' => 0.0,
                        'has_amount' => true,
                        'has_count' => true,
                        // `income_staff_detail=total`: the specialist amount is the edited source, else a derived total
                        'editable' => BudgetIncomeMetrics::isEditable($mid),
                        'derived' => BudgetIncomeMetrics::isDerived($mid),
                    ];
                } else {
                    if (($meta[$mid]['status_name'] ?? '') === '' && ($s['status_name'] ?? '') !== '') {
                        $meta[$mid]['status_name'] = (string)$s['status_name'];
                    }
                    if (($meta[$mid]['name'] ?? '') === '' || ($meta[$mid]['name'] ?? '') === $mid) {
                        $meta[$mid]['name'] = (string)($s['name'] ?? $meta[$mid]['name']);
                    }
                }
                $meta[$mid]['shifts'] = (float)($meta[$mid]['shifts'] ?? 0) + (float)($s['shifts'] ?? 0);
                $cells[$mid] = $cell($plans[$mid] ?? $none, (float)($s['amount'] ?? 0), (float)($s['count'] ?? 0), true);
            }
            foreach ($facts['staff_goods'] as $sg) {
                $mid = (string)($sg['metric_id'] ?? '');
                if ($mid === '') {
                    continue;
                }
                $meta[$mid] = [
                    'name' => (string)($sg['name'] ?? $mid),
                    'kind' => 'sg',
                    'user_id' => (int)($sg['user_id'] ?? 0),
                    'good_id' => (int)($sg['good_id'] ?? 0),
                    'has_amount' => true,
                    'has_count' => true,
                    'editable' => true,
                    'derived' => false,
                ];
                $cells[$mid] = $cell($plans[$mid] ?? $none, (float)($sg['amount'] ?? 0), (float)($sg['count'] ?? 0), true);
            }
            foreach ($facts['goods'] as $g) {
                $mid = (string)($g['metric_id'] ?? ('good:' . (int)($g['good_id'] ?? 0)));
                $meta[$mid] = [
                    'name' => (string)($g['name'] ?? $mid),
                    'kind' => 'good',
                    'good_id' => (int)($g['good_id'] ?? 0),
                    'has_amount' => true,
                    'has_count' => true,
                    'editable' => false,
                    'derived' => true,
                ];
                $cells[$mid] = $cell($plans[$mid] ?? $none, (float)($g['amount'] ?? 0), (float)($g['count'] ?? 0), true);
            }
            // plan-only staff / service / specialist × service rows of the month plan
            foreach ($plans as $mid => $pl) {
                if (!preg_match('/^(staff|good|sg):/', $mid)) {
                    continue;
                }
                if (!isset($cells[$mid])) {
                    $cells[$mid] = $cell($pl, 0.0, 0.0, false);
                }
                if (!isset($meta[$mid])) {
                    $kind = str_starts_with($mid, 'sg:') ? 'sg' : (str_starts_with($mid, 'staff:') ? 'staff' : 'good');
                    $uid = 0;
                    $gid = 0;
                    if (preg_match('/^staff:(\d+)$/', $mid, $mm)) {
                        $uid = (int)$mm[1];
                    } elseif (preg_match('/^sg:(\d+):(\d+)$/', $mid, $mm)) {
                        $uid = (int)$mm[1];
                        $gid = (int)$mm[2];
                    } elseif (preg_match('/^good:(\d+)$/', $mid, $mm)) {
                        $gid = (int)$mm[1];
                    }
                    $meta[$mid] = [
                        'name' => $mid,
                        'kind' => $kind,
                        'user_id' => $uid,
                        'good_id' => $gid,
                        'has_amount' => true,
                        'has_count' => true,
                        'editable' => $kind === 'sg' || BudgetIncomeMetrics::isEditable($mid),
                        'derived' => $kind !== 'sg' && BudgetIncomeMetrics::isDerived($mid),
                    ];
                }
            }
            $byWeek[$ws] = $cells;
        }
        $meta = self::nameUnlabelled($meta);

        $buildRows = static function (string $kind) use ($weeks, $byWeek, $meta, $catalog, $planned): array {
            $ids = [];
            if ($kind === 'metric') {
                foreach ($catalog as $mid => $m) {
                    if ($m['active'] || isset($planned[$mid])) {
                        $ids[] = $mid;
                    }
                }
            } else {
                foreach ($meta as $mid => $m) {
                    if (($m['kind'] ?? '') === $kind) {
                        $ids[] = (string)$mid;
                    }
                }
            }
            $rows = [];
            foreach ($ids as $mid) {
                $cells = [];
                $planSum = 0.0;
                $factSum = 0.0;
                $planCnt = 0.0;
                $factCnt = 0.0;
                foreach ($weeks as $w) {
                    $ws = $w['week_start'];
                    $c = $byWeek[$ws][$mid] ?? [
                        'plan' => 0.0, 'fact' => 0.0, 'plan_count' => 0.0, 'fact_count' => 0.0, 'fact_available' => false,
                    ];
                    $cells[$ws] = $c;
                    $planSum += (float)$c['plan'];
                    $factSum += (float)$c['fact'];
                    $planCnt += (float)$c['plan_count'];
                    $factCnt += (float)$c['fact_count'];
                }
                $m = $meta[$mid] ?? ['name' => $mid, 'has_amount' => true, 'has_count' => false];
                $uid = (int)($m['user_id'] ?? 0);
                if ($uid < 1 && preg_match('/^(?:staff|sg):(\d+)/', $mid, $mm)) {
                    $uid = (int)$mm[1];
                }
                $rows[] = [
                    'metric_id' => $mid,
                    'label' => (string)($m['name'] ?? $mid),
                    'kind' => (string)($m['kind'] ?? $kind),
                    'has_amount' => !empty($m['has_amount']),
                    'has_count' => !empty($m['has_count']),
                    'editable' => !empty($m['editable']),
                    'derived' => !empty($m['derived']),
                    'branch_scoped' => !array_key_exists('branch_scoped', $m) || !empty($m['branch_scoped']),
                    'active' => !array_key_exists('active', $m) || !empty($m['active']),
                    'user_id' => $uid,
                    'good_id' => (int)($m['good_id'] ?? 0),
                    'status_name' => (string)($m['status_name'] ?? ''),
                    'shifts' => (float)($m['shifts'] ?? 0),
                    'parent_staff' => $kind === 'sg' ? ('staff:' . $uid) : '',
                    'cells' => $cells,
                    'plan_amount' => $planSum,
                    'fact_amount' => $factSum,
                    'plan_count' => $planCnt,
                    'fact_count' => $factCnt,
                    'delta_amount' => $factSum - $planSum,
                ];
            }
            return $rows;
        };

        // staff section: specialist header + nested specialist × service rows
        $sgByUid = [];
        foreach ($buildRows('sg') as $sgr) {
            $sgByUid[(int)$sgr['user_id']][] = $sgr;
        }
        $staffRows = [];
        $seenUid = [];
        foreach ($buildRows('staff') as $sr) {
            $uid = (int)$sr['user_id'];
            $seenUid[$uid] = true;
            $staffRows[] = $sr;
            foreach ($sgByUid[$uid] ?? [] as $sgr) {
                $sgr['label'] = '↳ ' . $sgr['label'];
                $staffRows[] = $sgr;
            }
        }
        foreach ($sgByUid as $uid => $list) {
            if (isset($seenUid[$uid]) || $uid < 1) {
                continue;
            }
            $staffRows[] = [
                'metric_id' => 'staff:' . $uid,
                'label' => '#' . $uid,
                'kind' => 'staff',
                'has_amount' => true,
                'has_count' => true,
                'editable' => BudgetIncomeMetrics::isEditable('staff:' . $uid),
                'derived' => BudgetIncomeMetrics::isDerived('staff:' . $uid),
                'branch_scoped' => true,
                'active' => true,
                'user_id' => $uid,
                'good_id' => 0,
                'status_name' => '',
                'shifts' => 0.0,
                'parent_staff' => '',
                'cells' => [],
                'plan_amount' => 0.0,
                'fact_amount' => 0.0,
                'plan_count' => 0.0,
                'fact_count' => 0.0,
                'delta_amount' => 0.0,
            ];
            foreach ($list as $sgr) {
                $sgr['label'] = '↳ ' . $sgr['label'];
                $staffRows[] = $sgr;
            }
        }

        return [
            'period_ym' => $periodYm,
            'branch_id' => $branchId,
            'weeks' => $weeks,
            'metric_rows' => $buildRows('metric'),
            'staff_rows' => $staffRows,
            'good_rows' => $buildRows('good'),
        ];
    }

    /**
     * Plan lines to show: `month` = the month plan; `weeks` = the week grain if saved, else the day share of the
     * month plan. Branch -1 sums the levels.
     *
     * @return array<string,array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>
     */
    public static function effectiveLines(string $periodYm, string $mode, ?string $weekStart = null, int $branchId = 0): array
    {
        if ($mode !== 'weeks') {
            $month = self::findMonth($periodYm, $branchId);
            return is_array($month['lines'] ?? null) ? $month['lines'] : [];
        }
        $weekStart = BudgetPeriods::weekStart((string)($weekStart ?: date('Y-m-d')));
        if ($branchId < 0) {
            $out = [];
            foreach (self::levels($periodYm) as $level) {
                foreach (self::effectiveLines($periodYm, 'weeks', $weekStart, $level) as $mid => $ln) {
                    $out[$mid] = self::addLine($out[$mid] ?? null, $mid, $ln);
                }
            }
            return $out;
        }
        $week = self::findWeek($weekStart, $branchId, $periodYm);
        if ($week !== null && $week['lines'] !== []) {
            return $week['lines'];
        }
        $month = self::findMonth($periodYm, $branchId);
        if ($month === null || $month['lines'] === []) {
            return [];
        }
        $share = self::weekDayShare($periodYm, $weekStart, $branchId);
        $out = [];
        foreach ($month['lines'] as $mid => $ln) {
            $out[$mid] = [
                'metric_id' => $mid,
                'plan_value' => round((float)$ln['plan_value'] * $share, 2),
                'plan_count' => round((float)$ln['plan_count'] * $share, 2),
                'plan_amount' => round((float)$ln['plan_amount'] * $share, 2),
            ];
        }
        return $out;
    }

    /** Drop the month income plan with its week plans (demo reseed, tests). Branch -1 = every level. */
    public static function purgeMonth(string $periodYm, int $branchId = 0): void
    {
        if (!self::ready() || !preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return;
        }
        $pdo = Database::pdo();
        $where = 'PERIOD_YM = ?';
        $params = [$periodYm];
        if ($branchId >= 0) {
            $where .= ' AND ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $pdo->prepare(
            "DELETE l FROM base_budget_income_plan_lines l
             JOIN base_budget_income_plans p ON p.ID = l.ID_PLAN WHERE p.$where"
        )->execute($params);
        $pdo->prepare("DELETE FROM base_budget_income_plans WHERE $where")->execute($params);
    }

    /**
     * Replace the month plan of a branch level; then (optionally) push it into the open weeks and publish
     * `budget.income.saved` {ym, branch_id, by_staff, by_staff_all}.
     *
     * @param list<array{metric_id:string,plan_value?:float,plan_count?:float,plan_amount?:float}> $lines
     * @return array<string,mixed> the saved month (findMonth shape)
     */
    public static function saveMonth(string $periodYm, array $lines, string $note = '', bool $redistribute = true, int $branchId = 0): array
    {
        $lines = self::withDerivedFromStaff($lines);
        $out = self::save('month', $periodYm, null, $lines, $note, $branchId);
        if ($redistribute) {
            self::redistributeWeeks($periodYm, $branchId);
        }
        EventBus::emit('budget.income.saved', [
            'ym' => $periodYm,
            'branch_id' => $branchId,
            'by_staff' => self::byStaff($periodYm, $branchId),
            'by_staff_all' => self::byStaff($periodYm, BudgetBranch::ALL),
        ]);
        return self::findMonth($periodYm, $branchId) ?? $out;
    }

    /**
     * @param list<array{metric_id:string,plan_value?:float,plan_count?:float,plan_amount?:float}> $lines
     * @param ?string $ym month that owns the week copy; required for a border week with `calendar`
     *   (each month keeps its own clipped copy), else the month of the week's Thursday
     * @return array<string,mixed> the saved week (findWeek shape)
     */
    public static function saveWeek(string $weekStart, array $lines, string $note = '', int $branchId = 0, ?string $ym = null): array
    {
        $weekStart = BudgetPeriods::weekStart($weekStart);
        return self::save('week', self::resolveWeekYm($weekStart, $ym, $branchId, true), $weekStart, $lines, $note, $branchId);
    }

    /** Set one metric of the month plan and redistribute the open weeks. */
    public static function applyMonthLineEdit(
        string $periodYm,
        string $metricId,
        float $planAmount,
        ?float $planCount = null,
        int $branchId = 0
    ): array {
        $metricId = trim($metricId);
        self::assertEditableMetric($metricId);
        $existing = self::findMonth($periodYm, $branchId);
        $lines = [];
        foreach ($existing['lines'] ?? [] as $mid => $ln) {
            if ($mid !== $metricId) {
                $lines[] = $ln;
            }
        }
        $count = $planCount ?? 0.0;
        if ($planCount === null && isset($existing['lines'][$metricId])) {
            $count = (float)$existing['lines'][$metricId]['plan_count'];
        }
        $lines[] = ['metric_id' => $metricId, 'plan_amount' => $planAmount, 'plan_value' => $planAmount, 'plan_count' => $count];
        return self::saveMonth($periodYm, $lines, (string)($existing['note'] ?? ''), true, $branchId);
    }

    /** Set one metric of a week; the month line becomes the sum of the month's week plans of that metric. */
    public static function applyWeekLineEdit(
        string $weekStart,
        string $metricId,
        float $planAmount,
        ?float $planCount = null,
        int $branchId = 0,
        ?string $ym = null
    ): array {
        $metricId = trim($metricId);
        self::assertEditableMetric($metricId);
        $weekStart = BudgetPeriods::weekStart($weekStart);
        $periodYm = self::resolveWeekYm($weekStart, $ym, $branchId, true);
        $week = self::findWeek($weekStart, $branchId, $periodYm);
        $lines = [];
        foreach ($week['lines'] ?? [] as $mid => $ln) {
            if ($mid !== $metricId) {
                $lines[] = $ln;
            }
        }
        $count = $planCount ?? 0.0;
        if ($planCount === null && isset($week['lines'][$metricId])) {
            $count = (float)$week['lines'][$metricId]['plan_count'];
        }
        $lines[] = ['metric_id' => $metricId, 'plan_amount' => $planAmount, 'plan_value' => $planAmount, 'plan_count' => $count];
        self::saveWeek($weekStart, self::withDerivedFromStaff($lines), (string)($week['note'] ?? ''), $branchId, $periodYm);

        $sumAmt = 0.0;
        $sumCnt = 0.0;
        foreach (self::monthWeeks($periodYm, $branchId) as $w) {
            $wp = self::findWeek((string)$w['week_start'], $branchId, $periodYm);
            if ($wp === null || !isset($wp['lines'][$metricId])) {
                continue;
            }
            $sumAmt += (float)$wp['lines'][$metricId]['plan_amount'];
            $sumCnt += (float)$wp['lines'][$metricId]['plan_count'];
        }
        $month = self::findMonth($periodYm, $branchId);
        $monthLines = [];
        foreach ($month['lines'] ?? [] as $mid => $ln) {
            if ($mid !== $metricId) {
                $monthLines[] = $ln;
            }
        }
        $monthLines[] = [
            'metric_id' => $metricId,
            'plan_amount' => round($sumAmt, 2),
            'plan_value' => round($sumAmt, 2),
            'plan_count' => round($sumCnt, 2),
        ];
        // no redistribution: it would overwrite the sibling week edits
        return self::saveMonth($periodYm, $monthLines, (string)($month['note'] ?? ''), false, $branchId);
    }

    /** Reject edits of unknown metrics and of totals derived from the specialist × service lines. */
    public static function assertEditableMetric(string $metricId): void
    {
        $metricId = trim($metricId);
        if ($metricId === '') {
            throw new InvalidArgumentException(t('budget.income.err.metric'));
        }
        $m = BudgetIncomeMetrics::match($metricId);
        if ($m === null || !$m['plannable']) {
            throw new InvalidArgumentException(t('budget.income.err.metric'));
        }
        if (!$m['enabled']) {
            throw new InvalidArgumentException(t('budget.income.err.metric_off', ['id' => $metricId]));
        }
        if ($m['derived'] || !$m['editable']) {
            throw new InvalidArgumentException(t('budget.income.err.derived'));
        }
    }

    /**
     * Rebuild `staff:*`, `good:*`, `services`, `staff_load`, `revenue_by_dir`, `avg_check` from the
     * `sg:{user}:{good}` lines. Without sg lines the lines are only normalised (legacy totals stay as they are).
     *
     * @param list<array<string,mixed>>|array<string,array<string,mixed>> $lines
     * @return list<array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>
     */
    public static function withDerivedFromStaff(array $lines): array
    {
        // lines of switched-off metrics never take part (they are neither stored nor summed)
        $lines = array_values(array_filter($lines, static function ($ln): bool {
            $mid = is_array($ln) ? trim((string)($ln['metric_id'] ?? '')) : '';
            return $mid === '' || !BudgetIncomeMetrics::isOff($mid);
        }));
        if (BudgetIncomeMetrics::staffDetail() === 'total') {
            return self::withDerivedFromStaffTotals($lines);
        }
        $norm = static function (string $mid, array $ln): array {
            return [
                'metric_id' => $mid,
                'plan_amount' => (float)($ln['plan_amount'] ?? $ln['plan_value'] ?? 0),
                'plan_value' => (float)($ln['plan_value'] ?? $ln['plan_amount'] ?? 0),
                'plan_count' => (float)($ln['plan_count'] ?? 0),
            ];
        };
        $hasSg = false;
        foreach ($lines as $ln) {
            if (is_array($ln) && preg_match('/^sg:\d+:\d+$/', trim((string)($ln['metric_id'] ?? '')))) {
                $hasSg = true;
                break;
            }
        }
        if (!$hasSg) {
            $out = [];
            foreach ($lines as $ln) {
                $mid = is_array($ln) ? trim((string)($ln['metric_id'] ?? '')) : '';
                if ($mid !== '') {
                    $out[] = $norm($mid, $ln);
                }
            }
            return $out;
        }

        $keep = [];
        $sgByStaff = [];
        $sgByGood = [];
        $svcAmt = 0.0;
        $svcCnt = 0.0;
        foreach ($lines as $ln) {
            $mid = is_array($ln) ? trim((string)($ln['metric_id'] ?? '')) : '';
            if ($mid === '') {
                continue;
            }
            if (preg_match('/^(staff|good):\d+$/', $mid) || in_array($mid, self::DERIVED_FROM_SG, true)) {
                continue;
            }
            if (preg_match('/^sg:(\d+):(\d+)$/', $mid, $m)) {
                $uid = (int)$m[1];
                $gid = (int)$m[2];
                $amt = (float)($ln['plan_amount'] ?? $ln['plan_value'] ?? 0);
                $cnt = (float)($ln['plan_count'] ?? 0);
                $sgByStaff[$uid]['amount'] = ($sgByStaff[$uid]['amount'] ?? 0.0) + $amt;
                $sgByStaff[$uid]['count'] = ($sgByStaff[$uid]['count'] ?? 0.0) + $cnt;
                $sgByGood[$gid]['amount'] = ($sgByGood[$gid]['amount'] ?? 0.0) + $amt;
                $sgByGood[$gid]['count'] = ($sgByGood[$gid]['count'] ?? 0.0) + $cnt;
                $svcAmt += $amt;
                $svcCnt += $cnt;
            }
            $keep[$mid] = $norm($mid, $ln);
        }
        $total = static function (string $mid, float $amount, float $count): array {
            return [
                'metric_id' => $mid,
                'plan_amount' => round($amount, 2),
                'plan_value' => round($amount, 2),
                'plan_count' => round($count, 2),
            ];
        };
        foreach ($sgByStaff as $uid => $v) {
            $keep['staff:' . $uid] = $total('staff:' . $uid, $v['amount'], $v['count']);
        }
        foreach ($sgByGood as $gid => $v) {
            $keep['good:' . $gid] = $total('good:' . $gid, $v['amount'], $v['count']);
        }
        $keep['services'] = $total('services', $svcAmt, $svcCnt);
        $keep['staff_load'] = $total('staff_load', $svcAmt, (float)count($sgByStaff));
        $keep['revenue_by_dir'] = $total('revenue_by_dir', $svcAmt, 0.0);
        if ($svcCnt > 0) {
            $keep['avg_check'] = $total('avg_check', $svcAmt / $svcCnt, 0.0);
        }
        return array_values($keep);
    }

    /**
     * `income_staff_detail=total`: there are no specialist × service lines, the `staff:{user}` lines are the source.
     * `services`, `staff_load`, `revenue_by_dir` and `avg_check` are rebuilt from them; `good:*` is not planned.
     * Without staff lines the lines are only normalised.
     *
     * @param list<array<string,mixed>> $lines
     * @return list<array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>
     */
    private static function withDerivedFromStaffTotals(array $lines): array
    {
        $keep = [];
        $hasStaff = false;
        $amt = 0.0;
        $cnt = 0.0;
        $n = 0;
        foreach ($lines as $ln) {
            $mid = is_array($ln) ? trim((string)($ln['metric_id'] ?? '')) : '';
            if ($mid === '') {
                continue;
            }
            $isStaff = preg_match('/^staff:(\d+)$/', $mid, $m) === 1;
            if ($isStaff) {
                $hasStaff = true;
            }
            $keep[$mid] = [
                'metric_id' => $mid,
                'plan_amount' => (float)($ln['plan_amount'] ?? $ln['plan_value'] ?? 0),
                'plan_value' => (float)($ln['plan_value'] ?? $ln['plan_amount'] ?? 0),
                'plan_count' => (float)($ln['plan_count'] ?? 0),
            ];
        }
        if (!$hasStaff) {
            return array_values($keep);
        }
        foreach (self::DERIVED_FROM_SG as $mid) {
            unset($keep[$mid]);
        }
        foreach ($keep as $mid => $ln) {
            if (preg_match('/^staff:\d+$/', (string)$mid)) {
                $amt += $ln['plan_amount'];
                $cnt += $ln['plan_count'];
                $n++;
            }
        }
        $total = static function (string $mid, float $amount, float $count): array {
            return ['metric_id' => $mid, 'plan_amount' => round($amount, 2), 'plan_value' => round($amount, 2), 'plan_count' => round($count, 2)];
        };
        $keep['services'] = $total('services', $amt, $cnt);
        $keep['staff_load'] = $total('staff_load', $amt, (float)$n);
        $keep['revenue_by_dir'] = $total('revenue_by_dir', $amt, 0.0);
        if ($cnt > 0) {
            $keep['avg_check'] = $total('avg_check', $amt / $cnt, 0.0);
        }
        return array_values($keep);
    }

    /** Push the month plan of a level into its open weeks (past weeks keep their plan). @return int weeks written */
    public static function redistributeWeeks(string $periodYm, int $branchId = 0): int
    {
        if ($branchId < 0 || !self::ready() || !preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return 0;
        }
        $month = self::findMonth($periodYm, $branchId);
        if ($month === null || $month['lines'] === []) {
            return 0;
        }
        $weeks = self::monthWeeks($periodYm, $branchId);
        $today = date('Y-m-d');
        $open = [];
        /** @var array<string,array{amount:float,count:float}> $locked */
        $locked = [];
        foreach ($weeks as $w) {
            $ws = (string)$w['week_start'];
            if ($w['to'] < $today) {
                $wp = self::findWeek($ws, $branchId, $periodYm);
                foreach ($wp['lines'] ?? [] as $mid => $ln) {
                    $locked[$mid]['amount'] = ($locked[$mid]['amount'] ?? 0.0) + (float)$ln['plan_amount'];
                    $locked[$mid]['count'] = ($locked[$mid]['count'] ?? 0.0) + (float)$ln['plan_count'];
                }
            } else {
                $open[] = $w;
            }
        }
        if ($open === []) {
            return 0;
        }
        $daysOpen = 0;
        foreach ($open as $w) {
            $daysOpen += (int)$w['days'];
        }
        $daysOpen = max(1, $daysOpen);
        $n = 0;
        $lastIdx = count($open) - 1;
        /** @var array<string,array{amount:float,count:float}> $assigned */
        $assigned = [];
        foreach ($open as $i => $w) {
            $share = ((int)$w['days']) / $daysOpen;
            $weekLines = [];
            foreach ($month['lines'] as $mid => $ln) {
                $remainAmt = max(0.0, (float)$ln['plan_amount'] - (float)($locked[$mid]['amount'] ?? 0));
                $remainCnt = max(0.0, (float)$ln['plan_count'] - (float)($locked[$mid]['count'] ?? 0));
                if ($i === $lastIdx) {
                    $amt = round($remainAmt - (float)($assigned[$mid]['amount'] ?? 0), 2);
                    $cnt = round($remainCnt - (float)($assigned[$mid]['count'] ?? 0), 2);
                } else {
                    $amt = round($remainAmt * $share, 2);
                    $cnt = round($remainCnt * $share, 2);
                    $assigned[$mid]['amount'] = ($assigned[$mid]['amount'] ?? 0.0) + $amt;
                    $assigned[$mid]['count'] = ($assigned[$mid]['count'] ?? 0.0) + $cnt;
                }
                $weekLines[] = ['metric_id' => $mid, 'plan_amount' => $amt, 'plan_value' => $amt, 'plan_count' => $cnt];
            }
            self::saveWeek((string)$w['week_start'], $weekLines, '', $branchId, $periodYm);
            $n++;
        }
        return $n;
    }

    /**
     * Names for plan-only rows (no fact in the period): specialist name for `staff:*`, service name for `sg:*` / `good:*`.
     *
     * @param array<string,array<string,mixed>> $meta
     * @return array<string,array<string,mixed>>
     */
    private static function nameUnlabelled(array $meta): array
    {
        $uids = [];
        $gids = [];
        foreach ($meta as $mid => $m) {
            if (($m['name'] ?? '') !== $mid) {
                continue;
            }
            if (($m['kind'] ?? '') === 'staff' && (int)($m['user_id'] ?? 0) > 0) {
                $uids[(int)$m['user_id']] = true;
            } elseif ((int)($m['good_id'] ?? 0) > 0) {
                $gids[(int)$m['good_id']] = true;
            }
        }
        $lookup = static function (string $table, string $sql, array $ids): array {
            if ($ids === [] || !Database::tableExists($table)) {
                return [];
            }
            $st = Database::pdo()->prepare(sprintf($sql, implode(',', array_fill(0, count($ids), '?'))));
            $st->execute(array_keys($ids));
            return $st->fetchAll(PDO::FETCH_KEY_PAIR) ?: [];
        };
        $users = $lookup('base_users', "SELECT id, COALESCE(NULLIF(name, ''), login) FROM base_users WHERE id IN (%s)", $uids);
        $goods = $lookup('base_products', 'SELECT id, name FROM base_products WHERE id IN (%s)', $gids);
        foreach ($meta as $mid => $m) {
            if (($m['name'] ?? '') !== $mid) {
                continue;
            }
            $name = ($m['kind'] ?? '') === 'staff'
                ? (string)($users[(int)($m['user_id'] ?? 0)] ?? '')
                : (string)($goods[(int)($m['good_id'] ?? 0)] ?? '');
            if ($name !== '') {
                $meta[$mid]['name'] = $name;
            }
        }
        return $meta;
    }

    /** @return list<int> branch levels that have an income plan row in the month */
    private static function levels(string $periodYm): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->prepare('SELECT DISTINCT ID_BRANCH FROM base_budget_income_plans WHERE PERIOD_YM = ? ORDER BY ID_BRANCH');
        $st->execute([$periodYm]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    private static function weekYm(string $weekStart): string
    {
        return date('Y-m', (int)strtotime($weekStart . ' +3 days'));
    }

    /**
     * Plan month that owns a week row. `weeks` basis: the month of the Thursday. `calendar` basis: `$ym` (the week
     * must touch it); without it only a week that lies inside one month is unambiguous — a border week then throws
     * when `$strict` (writes), else falls back to the Thursday month (reads).
     */
    private static function resolveWeekYm(string $weekStart, ?string $ym, int $branchId, bool $strict): string
    {
        $thursday = self::weekYm($weekStart);
        $hasYm = $ym !== null && preg_match('/^\d{4}-\d{2}$/', $ym) === 1;
        $basisYm = $hasYm ? (string)$ym : $thursday;
        if (BudgetPeriods::basis(null, ['ym' => $basisYm, 'branch_id' => $branchId]) !== 'calendar') {
            return $thursday;
        }
        if ($hasYm) {
            foreach (self::monthWeeks((string)$ym, $branchId) as $w) {
                if ($w['week_start'] === $weekStart) {
                    return (string)$ym;
                }
            }
            if ($strict) {
                throw new InvalidArgumentException(t('budget.income.err.week_month', ['week' => $weekStart, 'ym' => (string)$ym]));
            }
            return $thursday;
        }
        if ($strict && substr($weekStart, 0, 7) !== date('Y-m', (int)strtotime($weekStart . ' +6 days'))) {
            throw new InvalidArgumentException(t('budget.income.err.week_ym', ['week' => $weekStart]));
        }
        return $thursday;
    }

    private static function weekDayShare(string $periodYm, string $weekStart, int $branchId = 0): float
    {
        $total = 0;
        $mine = 0;
        foreach (self::monthWeeks($periodYm, $branchId) as $w) {
            $total += (int)$w['days'];
            if ((string)$w['week_start'] === $weekStart) {
                $mine = (int)$w['days'];
            }
        }
        return $total < 1 || $mine < 1 ? 0.0 : $mine / $total;
    }

    /**
     * @param array<string,float|string>|null $acc
     * @param array<string,mixed> $ln
     * @return array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}
     */
    private static function addLine(?array $acc, string $mid, array $ln): array
    {
        return [
            'metric_id' => $mid,
            'plan_value' => round((float)($acc['plan_value'] ?? 0) + (float)($ln['plan_value'] ?? 0), 2),
            'plan_count' => round((float)($acc['plan_count'] ?? 0) + (float)($ln['plan_count'] ?? 0), 2),
            'plan_amount' => round((float)($acc['plan_amount'] ?? 0) + (float)($ln['plan_amount'] ?? 0), 2),
        ];
    }

    /** @return array<string,mixed>|null */
    private static function find(string $grain, string $periodYm, ?string $weekStart, int $branchId): ?array
    {
        if (!self::ready() || !preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return null;
        }
        $wsKey = ($grain === 'week' && $weekStart !== null) ? $weekStart : self::NO_WEEK;
        $sql = 'SELECT ID, GRAIN, PERIOD_YM, WEEK_START, ID_BRANCH, NOTE, DT_UPDATE FROM base_budget_income_plans
                WHERE GRAIN = ? AND PERIOD_YM = ? AND WEEK_START = ?';
        $params = [$grain, $periodYm, $wsKey];
        if ($branchId >= 0) {
            $sql .= ' AND ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $st = Database::pdo()->prepare($sql . ' ORDER BY ID_BRANCH ASC');
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return null;
        }
        $ws = (string)($rows[0]['WEEK_START'] ?? '');
        $head = [
            'id' => (int)$rows[0]['ID'],
            'grain' => (string)$rows[0]['GRAIN'],
            'period_ym' => (string)$rows[0]['PERIOD_YM'],
            'week_start' => ($ws !== '' && $ws !== self::NO_WEEK) ? $ws : null,
            'branch_id' => (int)$rows[0]['ID_BRANCH'],
            'note' => (string)($rows[0]['NOTE'] ?? ''),
            'dt_update' => (int)$rows[0]['DT_UPDATE'],
        ];
        if ($branchId >= 0) {
            return $head + ['lines' => self::linesMap([(int)$rows[0]['ID']])];
        }
        $ids = [];
        $branches = [];
        $dt = 0;
        foreach ($rows as $r) {
            $ids[] = (int)$r['ID'];
            $branches[] = (int)$r['ID_BRANCH'];
            $dt = max($dt, (int)$r['DT_UPDATE']);
        }
        return array_merge($head, [
            'id' => 0,
            'branch_id' => BudgetBranch::ALL,
            'note' => count($rows) === 1 ? $head['note'] : '',
            'dt_update' => $dt,
            'lines' => self::linesMap($ids),
            'branches' => $branches,
        ]);
    }

    /**
     * @param list<array<string,mixed>> $lines
     * @return array<string,mixed>
     */
    private static function save(string $grain, string $periodYm, ?string $weekStart, array $lines, string $note, int $branchId): array
    {
        if (!self::ready()) {
            throw new RuntimeException(t('budget.err.no_table'));
        }
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            throw new InvalidArgumentException(t('budget.plan.err.month'));
        }
        if ($branchId < 0) {
            throw new InvalidArgumentException(t('budget.plan.err.branch'));
        }
        $pdo = Database::pdo();
        $wsKey = ($grain === 'week' && $weekStart !== null) ? $weekStart : self::NO_WEEK;
        $now = time();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $existing = self::find($grain, $periodYm, $weekStart, $branchId);
            if ($existing !== null) {
                $id = (int)$existing['id'];
                $pdo->prepare('UPDATE base_budget_income_plans SET NOTE = ?, DT_UPDATE = ? WHERE ID = ?')->execute([$note, $now, $id]);
            } else {
                $pdo->prepare(
                    'INSERT INTO base_budget_income_plans (GRAIN, PERIOD_YM, WEEK_START, ID_BRANCH, NOTE, DT_UPDATE) VALUES (?,?,?,?,?,?)'
                )->execute([$grain, $periodYm, $wsKey, $branchId, $note, $now]);
                $id = (int)$pdo->lastInsertId();
            }
            // Lines of switched-off metrics are hidden, not deleted: they survive every save and come back when the
            // metric is switched on again. Everything else is replaced by the sent lines.
            $stored = $pdo->prepare('SELECT METRIC_ID FROM base_budget_income_plan_lines WHERE ID_PLAN = ?');
            $stored->execute([$id]);
            $hidden = [];
            foreach ($stored->fetchAll(PDO::FETCH_COLUMN) ?: [] as $storedMid) {
                if (BudgetIncomeMetrics::isOff((string)$storedMid)) {
                    $hidden[] = (string)$storedMid;
                }
            }
            if ($hidden === []) {
                $pdo->prepare('DELETE FROM base_budget_income_plan_lines WHERE ID_PLAN = ?')->execute([$id]);
            } else {
                $pdo->prepare(
                    'DELETE FROM base_budget_income_plan_lines WHERE ID_PLAN = ? AND METRIC_ID NOT IN ('
                    . implode(',', array_fill(0, count($hidden), '?')) . ')'
                )->execute(array_merge([$id], $hidden));
            }
            $ins = $pdo->prepare(
                'INSERT INTO base_budget_income_plan_lines (ID_PLAN, METRIC_ID, PLAN_VALUE, PLAN_COUNT, PLAN_AMOUNT) VALUES (?,?,?,?,?)'
            );
            $done = [];
            foreach ($lines as $ln) {
                $mid = is_array($ln) ? trim((string)($ln['metric_id'] ?? '')) : '';
                if ($mid === '' || isset($done[$mid]) || strlen($mid) > 64 || !BudgetIncomeMetrics::isPlannable($mid)) {
                    continue;
                }
                $done[$mid] = true;
                $ins->execute([
                    $id,
                    $mid,
                    (float)($ln['plan_value'] ?? $ln['plan_amount'] ?? 0),
                    (float)($ln['plan_count'] ?? 0),
                    (float)($ln['plan_amount'] ?? $ln['plan_value'] ?? 0),
                ]);
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $out = self::find($grain, $periodYm, $weekStart, $branchId);
        if ($out === null) {
            throw new RuntimeException(t('budget.err.no_table'));
        }
        return $out;
    }

    /**
     * Lines of one plan, or of several plans summed (all levels).
     *
     * @param list<int> $planIds
     * @return array<string,array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>
     */
    private static function linesMap(array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT METRIC_ID, PLAN_VALUE, PLAN_COUNT, PLAN_AMOUNT FROM base_budget_income_plan_lines
             WHERE ID_PLAN IN (' . implode(',', array_fill(0, count($planIds), '?')) . ') ORDER BY ID ASC'
        );
        $st->execute($planIds);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $mid = (string)$row['METRIC_ID'];
            if (BudgetIncomeMetrics::isOff($mid)) {
                continue; // switched off: stays stored, hidden from sums, derived totals and by_staff
            }
            $ln = [
                'plan_value' => (float)$row['PLAN_VALUE'],
                'plan_count' => (float)$row['PLAN_COUNT'],
                'plan_amount' => (float)$row['PLAN_AMOUNT'],
            ];
            $out[$mid] = count($planIds) === 1
                ? ['metric_id' => $mid] + $ln
                : self::addLine($out[$mid] ?? null, $mid, $ln);
        }
        return $out;
    }
}
