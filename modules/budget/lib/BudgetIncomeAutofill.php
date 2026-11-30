<?php
declare(strict_types=1);

/**
 * Fill empty income month plans of a branch level from a past period (+ uplift), cut by the schedule capacity of
 * each specialist (workweeks shifts, vacations); both schedule sources are optional.
 * Only planned metrics are filled (BudgetIncomeMetrics: switched-off ones have no facts and no lines); with
 * `income_staff_detail=total` the split is one `staff:{user}` amount per specialist instead of specialist × service.
 */
final class BudgetIncomeAutofill
{
    /** Funnel metrics: uplift only, no capacity cut. */
    public const FUNNEL = ['ads_spend', 'leads', 'clients_new', 'clients_rebook', 'clients_repeat', 'programs', 'cabinets_load'];

    /** Upper bound of the capacity factor, so «more shifts» does not blow the plan up. */
    private const MAX_FACTOR = 1.5;

    /**
     * @param array{base?:string,uplift_pct?:float|int|string,empty_only?:bool} $opts base: prev_month|prev_year
     * @return array{ok:bool,period_ym:string,base_ym:string,branch_id:int,uplift_pct:float,filled:int,skipped:int,
     *   reasons:list<array{code:string,message_key:string,user_id?:int,days?:float,factor?:float,base_units?:float,target_units?:float}>,
     *   plan:?array}
     */
    public static function run(string $periodYm, array $opts = [], int $branchId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            throw new InvalidArgumentException(t('budget.plan.err.month'));
        }
        $baseKind = (string)($opts['base'] ?? 'prev_month');
        if (!in_array($baseKind, ['prev_month', 'prev_year'], true)) {
            $baseKind = 'prev_month';
        }
        $uplift = (float)($opts['uplift_pct'] ?? 0);
        $emptyOnly = !isset($opts['empty_only']) || !empty($opts['empty_only']);
        $baseYm = date('Y-m', (int)strtotime($periodYm . '-01 ' . ($baseKind === 'prev_year' ? '-1 year' : '-1 month')));

        $baseFacts = BudgetIncomeFacts::collectMonth($baseYm, $branchId);
        $current = BudgetIncomePlansRepository::findMonth($periodYm, $branchId);
        $curLines = is_array($current['lines'] ?? null) ? $current['lines'] : [];

        $draft = self::draftFromFacts($baseFacts, 1.0 + ($uplift / 100.0));
        $cap = self::capacityFactors($baseYm, $periodYm, $branchId);
        $reasons = $cap['reasons'];
        $draft = self::applyCapacity($draft, $cap['factors']);

        $merged = [];
        $filled = 0;
        $skipped = 0;
        foreach ($curLines as $mid => $ln) {
            if ($emptyOnly && ((float)$ln['plan_amount'] > 0 || (float)$ln['plan_count'] > 0)) {
                $merged[$mid] = $ln;
                $skipped++;
            }
        }
        foreach ($draft as $mid => $ln) {
            if (isset($merged[$mid])) {
                continue;
            }
            if ((float)$ln['plan_amount'] <= 0 && (float)$ln['plan_count'] <= 0) {
                continue;
            }
            $merged[$mid] = $ln;
            $filled++;
        }

        $plan = BudgetIncomePlansRepository::saveMonth($periodYm, array_values($merged), (string)($current['note'] ?? ''), true, $branchId);

        return [
            'ok' => true,
            'period_ym' => $periodYm,
            'base_ym' => $baseYm,
            'branch_id' => $branchId,
            'uplift_pct' => $uplift,
            'filled' => $filled,
            'skipped' => $skipped,
            'reasons' => $reasons,
            'plan' => $plan,
        ];
    }

    /**
     * The month closest to `$periodYm` (itself first) whose procedures give a specialist × service split with
     * revenue; '' when none within `$span` months.
     */
    public static function nearestFactsMonth(string $periodYm, int $span = 12, int $branchId = 0): string
    {
        for ($d = 0; $d <= $span; $d++) {
            foreach ($d === 0 ? [0] : [-$d, $d] as $off) {
                $ym = date('Y-m', (int)strtotime($periodYm . '-01 ' . ($off >= 0 ? '+' : '') . $off . ' month'));
                if (self::serviceSplitTotal(BudgetIncomeFacts::collectMonth($ym, $branchId)) > 0) {
                    return $ym;
                }
            }
        }
        return '';
    }

    /**
     * Seed / bootstrap income plan: the specialist × service split of the nearest month with procedures, scaled so
     * that the services revenue equals `$targetRevenue`. Replaces the month's income plan of the level and its weeks.
     *
     * @return array{ok:bool,period_ym:string,branch_id:int,base_ym:string,scale:float,lines:int,services:?float,error?:string}
     */
    public static function seedToTarget(string $periodYm, float $targetRevenue, string $note = '', int $branchId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            throw new InvalidArgumentException(t('budget.plan.err.month'));
        }
        $out = ['ok' => false, 'period_ym' => $periodYm, 'branch_id' => $branchId, 'base_ym' => '', 'scale' => 0.0, 'lines' => 0, 'services' => null];
        $baseYm = $targetRevenue > 0 ? self::nearestFactsMonth($periodYm, 12, $branchId) : '';
        if ($baseYm === '') {
            $out['error'] = 'no_facts';
            return $out;
        }
        $facts = BudgetIncomeFacts::collectMonth($baseYm, $branchId);
        $scale = $targetRevenue / self::serviceSplitTotal($facts);
        $draft = self::draftFromFacts($facts, $scale);
        // rounding drift goes to the biggest specialist × service line, so the total is exactly the target
        $biggest = '';
        $sum = 0.0;
        $prefix = self::splitPrefix();
        foreach ($draft as $mid => $ln) {
            if (str_starts_with($mid, $prefix)) {
                $sum += (float)$ln['plan_amount'];
                if ($biggest === '' || (float)$ln['plan_amount'] > (float)$draft[$biggest]['plan_amount']) {
                    $biggest = $mid;
                }
            }
        }
        if ($biggest !== '') {
            $fixed = round((float)$draft[$biggest]['plan_amount'] + ($targetRevenue - $sum), 2);
            $draft[$biggest]['plan_amount'] = $fixed;
            $draft[$biggest]['plan_value'] = $fixed;
        }
        BudgetIncomePlansRepository::purgeMonth($periodYm, $branchId);
        BudgetIncomePlansRepository::saveMonth($periodYm, array_values($draft), $note, true, $branchId);
        $out['ok'] = true;
        $out['base_ym'] = $baseYm;
        $out['scale'] = round($scale, 4);
        $out['lines'] = count($draft);
        $out['services'] = BudgetIncomePlansRepository::monthServicesRevenue($periodYm, $branchId);
        return $out;
    }

    /** Line prefix of the editable split: `sg:` (specialist × service) or `staff:` (income_staff_detail=total). */
    private static function splitPrefix(): string
    {
        return BudgetIncomeMetrics::isEditable('staff:0') ? 'staff:' : 'sg:';
    }

    /** @param array<string,mixed> $facts */
    private static function serviceSplitTotal(array $facts): float
    {
        $sum = 0.0;
        $rows = $facts[self::splitPrefix() === 'staff:' ? 'staff' : 'staff_goods'] ?? null;
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row)) {
                $sum += (float)($row['amount'] ?? 0);
            }
        }
        return $sum;
    }

    /**
     * @param array<string,mixed> $facts
     * @return array<string,array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>
     */
    private static function draftFromFacts(array $facts, float $scale): array
    {
        $out = [];
        $metrics = is_array($facts['metrics'] ?? null) ? $facts['metrics'] : [];
        foreach (BudgetIncomeMetrics::catalog() as $meta) {
            $mid = $meta['id'];
            if ($meta['derived'] || !$meta['plannable']) {
                continue; // derived totals are rebuilt from sg:* on save
            }
            $f = $metrics[$mid] ?? null;
            if (!is_array($f) || empty($f['available'])) {
                continue;
            }
            $amt = (float)($f['amount'] ?? 0) * $scale;
            $out[$mid] = [
                'metric_id' => $mid,
                'plan_amount' => round($amt, 2),
                'plan_value' => round($amt, 2),
                'plan_count' => round((float)($f['count'] ?? 0) * $scale, 2),
            ];
        }
        // `income_staff_detail=total`: one amount per specialist is the editable source of the delivery plan
        if (self::splitPrefix() === 'staff:') {
            foreach (is_array($facts['staff'] ?? null) ? $facts['staff'] : [] as $s) {
                $uid = is_array($s) ? (int)($s['user_id'] ?? 0) : 0;
                if ($uid < 1) {
                    continue;
                }
                $mid = 'staff:' . $uid;
                $amt = round((float)($s['amount'] ?? 0) * $scale, 2);
                $out[$mid] = [
                    'metric_id' => $mid,
                    'plan_amount' => $amt,
                    'plan_value' => $amt,
                    'plan_count' => round((float)($s['count'] ?? 0) * $scale, 2),
                ];
            }
            return $out;
        }
        // specialist × service is the editable source of the delivery plan
        foreach (is_array($facts['staff_goods'] ?? null) ? $facts['staff_goods'] : [] as $sg) {
            if (!is_array($sg)) {
                continue;
            }
            $mid = (string)($sg['metric_id'] ?? '');
            if (!preg_match('/^sg:\d+:\d+$/', $mid)) {
                $uid = (int)($sg['user_id'] ?? 0);
                $gid = (int)($sg['good_id'] ?? 0);
                if ($uid < 1 || $gid < 1) {
                    continue;
                }
                $mid = 'sg:' . $uid . ':' . $gid;
            }
            $out[$mid] = [
                'metric_id' => $mid,
                'plan_amount' => round((float)($sg['amount'] ?? 0) * $scale, 2),
                'plan_value' => round((float)($sg['amount'] ?? 0) * $scale, 2),
                'plan_count' => round((float)($sg['count'] ?? 0) * $scale, 2),
            ];
        }
        return $out;
    }

    /**
     * Scale each specialist × service line by its specialist's capacity factor (totals are rebuilt on save).
     *
     * @param array<string,array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}> $draft
     * @param array<int,float> $factors
     * @return array<string,array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>
     */
    private static function applyCapacity(array $draft, array $factors): array
    {
        if ($factors === []) {
            return $draft;
        }
        foreach ($draft as $mid => $ln) {
            if (!preg_match('/^(?:sg:(\d+):\d+|staff:(\d+))$/', $mid, $m)) {
                continue;
            }
            $f = $factors[(int)($m[2] ?? 0) ?: (int)$m[1]] ?? 1.0;
            if ($f >= 0.999) {
                continue;
            }
            $draft[$mid]['plan_amount'] = round((float)$ln['plan_amount'] * $f, 2);
            $draft[$mid]['plan_value'] = $draft[$mid]['plan_amount'];
            $draft[$mid]['plan_count'] = round((float)$ln['plan_count'] * $f, 2);
        }
        return $draft;
    }

    /**
     * Target shift units / base shift units per specialist; vacation days of the target month cut the target units.
     *
     * @return array{factors:array<int,float>,reasons:list<array<string,mixed>>}
     */
    private static function capacityFactors(string $baseYm, string $targetYm, int $branchId): array
    {
        if (!ModuleManager::isEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            return ['factors' => [], 'reasons' => [[
                'code' => 'no_workweeks',
                'message_key' => 'budget.income.reason.no_workweeks',
            ]]];
        }
        $reasons = [];
        $factors = [];
        $baseUnits = self::shiftUnitsForMonth($baseYm, $branchId);
        $targetUnits = self::shiftUnitsForMonth($targetYm, $branchId);
        $vacDays = self::vacationDaysByUser($targetYm);
        $userIds = array_unique(array_merge(array_keys($baseUnits), array_keys($targetUnits), array_keys($vacDays)));
        foreach ($userIds as $uid) {
            $uid = (int)$uid;
            $base = (float)($baseUnits[$uid] ?? 0);
            $tgt = (float)($targetUnits[$uid] ?? 0);
            $vDays = (float)($vacDays[$uid] ?? 0);
            if ($vDays > 0 && $tgt > 0) {
                $tgt = max(0.0, $tgt - $vDays);
                $reasons[] = [
                    'code' => 'vacation',
                    'user_id' => $uid,
                    'days' => $vDays,
                    'message_key' => 'budget.income.reason.vacation',
                ];
            }
            if ($base <= 0) {
                $factors[$uid] = 1.0; // no base schedule: do not invent a cut
                continue;
            }
            $f = min(self::MAX_FACTOR, max(0.0, $tgt / $base));
            $factors[$uid] = $f;
            if ($f < 0.999) {
                $reasons[] = [
                    'code' => 'short_schedule',
                    'user_id' => $uid,
                    'factor' => round($f, 3),
                    'base_units' => $base,
                    'target_units' => $tgt,
                    'message_key' => 'budget.income.reason.short_schedule',
                ];
            }
        }
        return ['factors' => $factors, 'reasons' => $reasons];
    }

    /** @return array<int,float> user id => shifts in the month (one unit per shift) */
    private static function shiftUnitsForMonth(string $periodYm, int $branchId): array
    {
        $from = (int)strtotime($periodYm . '-01 00:00:00');
        $to = (int)strtotime(date('Y-m-t', $from) . ' 00:00:00 +1 day');
        $branch = $branchId > 0 && BudgetBranch::isActive() ? $branchId : null;
        $out = [];
        foreach (WorkweeksRepository::listForDayRange($from, $to, $branch) as $shifts) {
            foreach (is_array($shifts) ? $shifts : [] as $sh) {
                $uid = is_array($sh) ? (int)($sh['id_operator'] ?? $sh['ID_OPERATOR'] ?? 0) : 0;
                if ($uid > 0) {
                    $out[$uid] = ($out[$uid] ?? 0.0) + 1.0;
                }
            }
        }
        return $out;
    }

    /** @return array<int,float> user id => vacation days overlapping the month */
    private static function vacationDaysByUser(string $periodYm): array
    {
        if (!ModuleManager::isEnabled('vacations') || !Database::tableExists('base_vacations')) {
            return [];
        }
        $from = (int)strtotime($periodYm . '-01 00:00:00');
        $to = (int)strtotime(date('Y-m-t', $from) . ' 23:59:59');
        $st = Database::pdo()->prepare(
            'SELECT ID_USER AS user_id, DT_START AS dt_start, DT_END AS dt_end FROM base_vacations WHERE DT_START <= ? AND DT_END >= ?'
        );
        $st->execute([$to, $from]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $uid = (int)$row['user_id'];
            if ($uid < 1) {
                continue;
            }
            $vs = max($from, (int)$row['dt_start']);
            $ve = min($to, (int)$row['dt_end']);
            if ($ve < $vs) {
                continue;
            }
            $out[$uid] = ($out[$uid] ?? 0.0) + max(1.0, round(($ve - $vs) / 86400, 1));
        }
        return $out;
    }
}
