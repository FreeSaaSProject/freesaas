<?php
declare(strict_types=1);

/**
 * Write one scenario into the existing month plans. The draft itself never touches the budget.
 * Target revenue of the budget plan is the planned services sum, so /budget and /budget/income agree.
 * Fund amounts stay the model's rubles; percents are recomputed on that target.
 */
final class PlannerApply
{
    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @param list<string> $months
     * @return array<string,mixed>
     */
    public static function preview(array $base, array $scenario, array $months, int $branchId): array
    {
        $result = PlannerModel::evaluate($base, PlannerModel::normalize($base, $scenario));
        $target = self::target($result);
        $rows = [];
        foreach ($months as $ym) {
            $rows[] = self::monthPreview($ym, $branchId, $result, $target);
        }
        return [
            'target' => $target,
            'cash' => (float)$result['values']['cash'],
            'services' => (float)$result['values']['services'],
            'berd' => ModuleManager::isEnabled('fp_berd'),
            'months' => $rows,
        ];
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $scenario
     * @param list<string> $months
     * @return array<string,mixed>
     */
    public static function apply(array $base, array $scenario, array $months, int $branchId, bool $confirm, string $variant): array
    {
        if (!Auth::can('budget.edit')) {
            throw new RuntimeException(t('planner.err.apply_perm'));
        }
        if ($branchId < 0) {
            throw new RuntimeException(t('budget.plan.err.branch'));
        }
        $scenario = PlannerModel::normalize($base, $scenario);
        $result = PlannerModel::evaluate($base, $scenario);
        $target = self::target($result);
        if ($target <= 0) {
            throw new RuntimeException(t('planner.err.no_target'));
        }
        $written = [];
        foreach ($months as $ym) {
            $guard = BudgetPlan::guard($ym, null, $branchId);
            if (!empty($guard['locked'])) {
                throw new RuntimeException(t('budget.plan.err.locked', ['ym' => $ym]));
            }
            if (!empty($guard['needs_confirm']) && !$confirm) {
                throw new InvalidArgumentException(t('budget.plan.err.confirm', [
                    'n' => (string)(int)($guard['flows']['dps_n'] ?? 0),
                    'sum' => number_format((float)($guard['flows']['dps_sum'] ?? 0), 0, '.', ' '),
                ]));
            }
            $lines = self::budgetLines($result, $target, $ym, $branchId);
            BudgetPlan::save($ym, $lines, [
                'target_revenue' => $target,
                'confirm' => $confirm,
                'note' => t('planner.apply.note'),
                'variant' => $variant,
                'context' => 'ui',
            ], $branchId);
            if (BudgetIncomePlansRepository::ready()) {
                BudgetIncomePlansRepository::saveMonth(
                    $ym,
                    self::incomeLines($base, $result, $ym, $branchId),
                    t('planner.apply.note'),
                    true,
                    $branchId
                );
            }
            $written[] = $ym;
        }
        return ['written' => $written, 'target' => $target, 'link' => $written === [] ? null : BudgetIncomeLink::check($written[0], $branchId)];
    }

    /** @param array<string,mixed> $result */
    private static function target(array $result): float
    {
        $services = (float)($result['values']['services'] ?? 0);
        if ($services > 0) {
            return round($services, 2);
        }
        return round((float)($result['values']['cash'] ?? 0), 2);
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private static function monthPreview(string $ym, int $branchId, array $result, float $target): array
    {
        $guard = BudgetPlan::ready() ? BudgetPlan::guard($ym, null, $branchId) : ['locked' => false, 'needs_confirm' => false, 'state' => ''];
        $plan = BudgetPlan::find($ym, $branchId);
        $income = BudgetIncomePlansRepository::ready() ? BudgetIncomePlansRepository::findMonth($ym, $branchId) : null;
        $beforeFunds = [];
        foreach ((array)($plan['lines'] ?? []) as $aid => $ln) {
            $beforeFunds[(int)$aid] = (float)$ln['amount'];
        }
        $funds = [];
        foreach ((array)$result['funds'] as $f) {
            $funds[] = [
                'id' => (int)$f['id'],
                'name' => (string)$f['name'],
                'before' => $beforeFunds[(int)$f['id']] ?? 0.0,
                'after' => (float)$f['amount'],
            ];
        }
        $incomeBefore = is_array($income['lines'] ?? null) ? $income['lines'] : [];
        $metric = static function (array $lines, string $id, string $field): float {
            return (float)($lines[$id][$field] ?? 0);
        };
        return [
            'ym' => $ym,
            'locked' => !empty($guard['locked']),
            'needs_confirm' => !empty($guard['needs_confirm']),
            'state' => (string)($guard['state'] ?? ''),
            'target_before' => $plan !== null ? (float)$plan['target_revenue'] : 0.0,
            'target_after' => $target,
            'funds' => $funds,
            'income' => [
                ['id' => 'leads', 'before' => $metric($incomeBefore, 'leads', 'plan_count'), 'after' => (float)$result['values']['leads']],
                ['id' => 'clients_new', 'before' => $metric($incomeBefore, 'clients_new', 'plan_count'), 'after' => (float)$result['values']['clients_new']],
                ['id' => 'clients_repeat', 'before' => $metric($incomeBefore, 'clients_repeat', 'plan_count'), 'after' => (float)$result['values']['clients_repeat']],
                ['id' => 'services', 'before' => $metric($incomeBefore, 'services', 'plan_amount'), 'after' => (float)$result['values']['services']],
                ['id' => 'programs', 'before' => $metric($incomeBefore, 'programs', 'plan_amount'), 'after' => (float)$result['values']['programs']],
                ['id' => 'income_cash', 'before' => $metric($incomeBefore, 'income_cash', 'plan_amount'), 'after' => (float)$result['values']['cash']],
            ],
        ];
    }

    /**
     * @param array<string,mixed> $result
     * @return array<int,array{mode:string,pct:float,amount:float}>
     */
    private static function budgetLines(array $result, float $target, string $ym, int $branchId): array
    {
        $input = (string)BudgetSettings::get('plan_input', ['ym' => $ym, 'branch_id' => $branchId, 'scope' => 'plan']);
        $pctOnly = $input === 'pct' || ModuleManager::isEnabled('fp_berd');
        $lines = [];
        $sumPct = 0.0;
        foreach ((array)$result['funds'] as $f) {
            $amount = round((float)$f['amount'], 2);
            if ($amount <= 0) {
                continue;
            }
            $pct = $target > 0 ? round(100.0 * $amount / $target, 2) : 0.0;
            if ($pctOnly) {
                if ($pct <= 0) {
                    continue;
                }
                if ($pct > 100) {
                    throw new RuntimeException(t('planner.err.pct', ['name' => (string)$f['name']]));
                }
                $lines[(int)$f['id']] = ['mode' => 'pct', 'pct' => $pct, 'amount' => $amount];
                $sumPct += $pct;
            } else {
                $mode = in_array((string)$f['hold'], ['amount', 'ads'], true) ? 'amount' : 'pct';
                if ($input === 'amount') {
                    $mode = 'amount';
                }
                $lines[(int)$f['id']] = ['mode' => $mode, 'pct' => $pct, 'amount' => $amount];
                if ($mode === 'pct') {
                    $sumPct += $pct;
                }
            }
        }
        if ($sumPct > 100.0001) {
            throw new RuntimeException(t('budget.plan.err.sum', ['sum' => number_format($sumPct, 2, '.', '')]));
        }
        if ($lines === []) {
            throw new RuntimeException(t('budget.plan.err.empty'));
        }
        return $lines;
    }

    /**
     * @param array<string,mixed> $base
     * @param array<string,mixed> $result
     * @return list<array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>
     */
    private static function incomeLines(array $base, array $result, string $ym, int $branchId): array
    {
        $v = $result['values'];
        $lines = [];
        $put = static function (string $id, float $amount, float $count) use (&$lines): void {
            $lines[] = [
                'metric_id' => $id,
                'plan_amount' => round($amount, 2),
                'plan_value' => round($amount, 2),
                'plan_count' => round($count, 2),
            ];
        };
        $put('leads', 0.0, (float)$v['leads']);
        $put('clients_new', 0.0, (float)$v['clients_new']);
        $put('clients_repeat', 0.0, (float)$v['clients_repeat']);
        $put('clients_rebook', 0.0, (float)$v['clients_rebook']);
        $put('ads_spend', (float)$v['ads'], 0.0);
        $put('programs', (float)$v['programs'], 0.0);
        $put('income_cash', (float)$v['cash'], 0.0);

        $scaled = self::scaleDelivery($base, $result, $ym, $branchId);
        if ($scaled === []) {
            $put('services', (float)$v['services'], (float)$v['visits']);
            $put('avg_check', (float)$v['avg_check'], 0.0);
        } else {
            foreach ($scaled as $ln) {
                $lines[] = $ln;
            }
        }
        return $lines;
    }

    /**
     * Specialist × service lines, each scaled by the new sum of its direction.
     *
     * @param array<string,mixed> $base
     * @param array<string,mixed> $result
     * @return list<array{metric_id:string,plan_value:float,plan_count:float,plan_amount:float}>
     */
    private static function scaleDelivery(array $base, array $result, string $ym, int $branchId): array
    {
        if (!ModuleManager::isEnabled('procedures')) {
            return [];
        }
        $source = [];
        $month = BudgetIncomePlansRepository::ready() ? BudgetIncomePlansRepository::findMonth($ym, $branchId) : null;
        foreach ((array)($month['lines'] ?? []) as $mid => $ln) {
            if (preg_match('/^sg:\d+:\d+$/', (string)$mid)) {
                $source[] = [
                    'metric_id' => (string)$mid,
                    'amount' => (float)$ln['plan_amount'],
                    'count' => (float)$ln['plan_count'],
                ];
            }
        }
        if ($source === []) {
            $from = $ym . '-01';
            $ctx = [
                'start' => (int)strtotime($from . ' 00:00:00'),
                'end' => (int)strtotime(date('Y-m-t', (int)strtotime($from)) . ' 00:00:00 +1 day'),
                'branch_id' => $branchId,
            ];
            foreach (BudgetIncomeFacts::staffGoodsBreakdown($ctx) as $row) {
                $source[] = [
                    'metric_id' => (string)$row['metric_id'],
                    'amount' => (float)$row['amount'],
                    'count' => (float)$row['count'],
                ];
            }
        }
        if ($source === [] && is_array($base['months'] ?? null) && $base['months'] !== []) {
            $last = (string)$base['months'][count($base['months']) - 1];
            $from = $last . '-01';
            $ctx = [
                'start' => (int)strtotime($from . ' 00:00:00'),
                'end' => (int)strtotime(date('Y-m-t', (int)strtotime($from)) . ' 00:00:00 +1 day'),
                'branch_id' => $branchId,
            ];
            foreach (BudgetIncomeFacts::staffGoodsBreakdown($ctx) as $row) {
                $source[] = [
                    'metric_id' => (string)$row['metric_id'],
                    'amount' => (float)$row['amount'],
                    'count' => (float)$row['count'],
                ];
            }
        }
        if ($source === []) {
            return [];
        }
        $types = self::goodTypes();
        $oldDir = [];
        foreach ($source as $row) {
            $gid = (int)substr(strrchr($row['metric_id'], ':') ?: ':0', 1);
            $dir = $types[$gid] ?? 0;
            $oldDir[$dir] = ($oldDir[$dir] ?? 0.0) + (float)$row['amount'];
        }
        $newDir = [];
        foreach ((array)$result['directions'] as $d) {
            $newDir[(int)$d['id']] = (float)$d['amount'];
        }
        $svcOld = (float)($base['services'] ?? 0);
        $svcNew = (float)$result['values']['services'];
        $fallback = $svcOld > 0 ? $svcNew / $svcOld : 1.0;
        $visitOld = (float)($base['visits'] ?? 0);
        $visitNew = (float)$result['values']['visits'];
        $countFactor = $visitOld > 0 ? $visitNew / $visitOld : $fallback;
        $out = [];
        $sum = 0.0;
        foreach ($source as $row) {
            $gid = (int)substr(strrchr($row['metric_id'], ':') ?: ':0', 1);
            $dir = $types[$gid] ?? 0;
            $factor = (($oldDir[$dir] ?? 0) > 0 && isset($newDir[$dir])) ? $newDir[$dir] / $oldDir[$dir] : $fallback;
            $amount = round((float)$row['amount'] * $factor, 2);
            $count = round((float)$row['count'] * $countFactor, 2);
            $sum += $amount;
            $out[] = [
                'metric_id' => $row['metric_id'],
                'plan_amount' => $amount,
                'plan_value' => $amount,
                'plan_count' => $count,
            ];
        }
        // Keep the derived services line on the scenario sum, to the kopeck.
        $want = round($svcNew, 2);
        $drift = round($want - $sum, 2);
        if ($out !== [] && abs($drift) >= 0.01) {
            $out[0]['plan_amount'] = round($out[0]['plan_amount'] + $drift, 2);
            $out[0]['plan_value'] = $out[0]['plan_amount'];
        }
        return $out;
    }

    /** @return array<int,int> good id => direction id */
    private static function goodTypes(): array
    {
        if (!Database::tableExists('base_products') || !Database::columnExists('base_products', 'type_id')) {
            return [];
        }
        $out = [];
        $st = Database::pdo()->query('SELECT id, type_id FROM base_products');
        foreach ($st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $r) {
            $out[(int)$r['id']] = (int)$r['type_id'];
        }
        return $out;
    }
}
