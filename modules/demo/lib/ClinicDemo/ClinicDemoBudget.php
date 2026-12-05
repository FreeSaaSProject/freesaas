<?php
declare(strict_types=1);

require_once __DIR__ . '/ClinicDemoPlan.php';
require_once __DIR__ . '/ClinicDemoManifest.php';

/**
 * Budget stage: specialist month plans (rates), budget articles on the demo move types, a month plan for every
 * month of the anchor year and the income plans that split each target by specialist × service.
 * Targets: actual revenue for past months (month span of `month_basis`), the run-rate for the current month
 * (once a week of it has passed), seasonality from the last full month for the future. Income plans publish `budget.income.saved`, so rates
 * turns the staff plan sums into SOURCE=budget rows (norms and bonus tiers stay).
 * Soft stage: each part runs only when its module is enabled.
 */
final class ClinicDemoBudget
{
    private ClinicDemoManifest $m;

    public function __construct(ClinicDemoManifest $manifest)
    {
        $this->m = $manifest;
    }

    /** @return array<string,mixed> */
    public function run(): array
    {
        $out = ['staff_plans' => 0, 'articles' => 0, 'plans' => 0, 'income_plans' => 0, 'months' => [], 'skipped' => []];
        if (ModuleManager::isEnabled('rates')) {
            $out['staff_plans'] = $this->ensureStaffPlans();
        } else {
            $out['skipped'][] = 'rates';
        }
        if (!ModuleManager::isEnabled('budget') || !class_exists('BudgetPlan') || !BudgetPlan::ready()) {
            $out['skipped'][] = 'budget';
            return $out;
        }
        // Older clinic seeds may lack salary_doc / it / hr / owner_draw in index.move_types.
        require_once __DIR__ . '/ClinicDemoMoney.php';
        $out['types'] = count((new ClinicDemoMoney($this->m))->syncTypes());
        $this->m->save();
        $articles = $this->ensureArticles();
        $out['articles'] = count($articles);
        if ($articles === []) {
            $out['skipped'][] = 'budget_articles';
            return $out;
        }
        $this->seedPlans($articles, $out);
        return $out;
    }

    private function ensureStaffPlans(): int
    {
        require_once base_path('modules/rates/lib/StaffPlansRepository.php');
        if (!StaffPlansRepository::tableReady()) {
            return 0;
        }
        $staff = (array)$this->m->get('index.staff', []);
        $n = 0;
        foreach (ClinicDemoPlan::staffPlans() as $row) {
            $op = (int)($staff[(string)$row['staff']] ?? 0);
            $ym = (string)$row['period_ym'];
            if ($op < 1 || $ym === '') {
                continue;
            }
            $existing = StaffPlansRepository::findByOperatorPeriod($op, $ym);
            $id = StaffPlansRepository::save($existing !== null ? (int)$existing['id'] : null, [
                'operator_id' => $op,
                'period_ym' => $ym,
                'plan_sum' => (float)$row['plan_sum'],
                'norm_rub_hour' => (float)$row['norm_rub_hour'],
                'bonus_tiers' => (string)($row['bonus_tiers'] ?? ''),
                'note' => (string)($row['note'] ?? ClinicDemoPlan::org()),
            ]);
            $this->m->add('staff_plans', $id);
            $n++;
        }
        return $n;
    }

    /**
     * Articles keyed by code (existing codes are updated in place, never duplicated).
     *
     * @return array<string,array{id:int,def:array<string,mixed>}>
     */
    private function ensureArticles(): array
    {
        $types = array_map('intval', (array)$this->m->get('index.move_types', []));
        $labels = ClinicDemoPlan::moneyLabels();
        $out = [];
        $sort = 10;
        foreach (ClinicDemoPlan::budgetArticles() as $code => $def) {
            $typeId = (int)($types[$def['type']] ?? 0);
            if ($typeId < 1) {
                continue;
            }
            $st = Database::pdo()->prepare('SELECT ID FROM base_budget_articles WHERE CODE = ? LIMIT 1');
            $st->execute([$code]);
            $existing = (int)$st->fetchColumn();
            $id = BudgetArticlesRepository::save($existing > 0 ? $existing : null, [
                'code' => $code,
                'name' => (string)($labels[$def['type']] ?? $code),
                'kind' => $def['kind'],
                'section' => $def['section'],
                'behavior' => $def['behavior'],
                'type_id' => $typeId,
                'flag_mkt' => $def['kind'] === 'mkt' ? 1 : 0,
                'scope' => 'any',
                'sort' => $sort,
                'enabled' => 1,
            ], ['context' => 'seed']);
            if ($existing < 1) {
                $this->m->add('budget_articles', $id);
            }
            $out[$code] = ['id' => $id, 'def' => $def];
            $sort += 10;
        }
        return $out;
    }

    /**
     * @param array<string,array{id:int,def:array<string,mixed>}> $articles
     * @param array<string,mixed> $out
     */
    private function seedPlans(array $articles, array &$out): void
    {
        $now = ClinicDemoPlan::anchorTs();
        $year = (int)date('Y', $now);
        $finance = (array)(ClinicDemoPlan::finance()['expenses'] ?? []);
        $baseYm = '';
        $baseRevenue = 0.0;
        $pdo = Database::pdo();
        for ($m = 1; $m <= 12; $m++) {
            $ym = sprintf('%04d-%02d', $year, $m);
            $span = BudgetPeriods::monthSpan($ym);
            if ($span === null) {
                continue;
            }
            $state = BudgetPlan::state($ym, $now);
            if ($state === BudgetPlan::STATE_PAST) {
                $target = BudgetRevenue::sum($span['from'], $span['end'], 0);
                if ($target > 0) {
                    $baseYm = $ym;
                    $baseRevenue = $target;
                } else {
                    // Past month with no ledger income yet (partial reseed / empty prehistory): still plant a plan.
                    $target = ClinicDemoPlan::budgetTargetRevenue($ym, $baseYm, $baseRevenue);
                }
            } elseif ($state === BudgetPlan::STATE_CURRENT && $now - $span['from'] >= 7 * 86400) {
                $elapsed = $now - $span['from'];
                $target = BudgetRevenue::sum($span['from'], $now, 0) * ($span['end'] - $span['from']) / $elapsed;
                if ($target <= 0) {
                    $target = ClinicDemoPlan::budgetTargetRevenue($ym, $baseYm, $baseRevenue);
                }
            } else {
                $target = ClinicDemoPlan::budgetTargetRevenue($ym, $baseYm, $baseRevenue);
            }
            $target = round($target / 10000) * 10000;
            if ($target <= 0) {
                continue;
            }

            $planInput = (string)BudgetSettings::get('plan_input', ['ym' => $ym, 'branch_id' => 0, 'scope' => 'plan']);
            $lines = [];
            foreach ($articles as $a) {
                $def = $a['def'];
                if ($def['kind'] === 'rev') {
                    continue;
                }
                $amount = (float)$def['amount'];
                if ($def['fin'] !== '' && isset($finance[$ym][$def['fin']])) {
                    $amount = (float)$finance[$ym][$def['fin']];
                }
                $line = $def['mode'] === 'pct'
                    ? ['mode' => 'pct', 'pct' => (float)$def['pct']]
                    : ['mode' => 'amount', 'amount' => $amount];
                if ($planInput === 'pct' && $line['mode'] === 'amount') {
                    $line = ['mode' => 'pct', 'pct' => round(100 * $amount / $target, 2)];
                } elseif ($planInput === 'amount' && $line['mode'] === 'pct') {
                    $line = ['mode' => 'amount', 'amount' => round($target * (float)$def['pct'] / 100, 2)];
                }
                $lines[$a['id']] = $line;
            }
            // plan_input=pct refuses Σ% > 100 — scale fixed-cost conversions into the room left for profit.
            if ($planInput === 'pct') {
                $sumPct = 0.0;
                foreach ($lines as $ln) {
                    if (($ln['mode'] ?? '') === 'pct') {
                        $sumPct += (float)($ln['pct'] ?? 0);
                    }
                }
                $maxPct = 95.0;
                if ($sumPct > $maxPct && $sumPct > 0) {
                    $scale = $maxPct / $sumPct;
                    foreach ($lines as $aid => $ln) {
                        if (($ln['mode'] ?? '') === 'pct') {
                            $lines[$aid]['pct'] = round((float)$ln['pct'] * $scale, 2);
                        }
                    }
                }
            }
            $existed = BudgetPlan::find($ym, 0) !== null;
            $res = BudgetPlan::save($ym, $lines, [
                'target_revenue' => $target,
                'note' => ClinicDemoPlan::org(),
                'context' => 'seed',
                'force' => true,
            ], 0);
            $planId = (int)($res['plan']['id'] ?? 0);
            if ($planId > 0 && !$existed) {
                $this->m->add('budget_plans', $planId);
            }
            $out['plans']++;

            $income = BudgetIncomeAutofill::seedToTarget($ym, $target, ClinicDemoPlan::org(), 0);
            if (!empty($income['ok'])) {
                $out['income_plans']++;
                $st = $pdo->prepare('SELECT ID FROM base_budget_income_plans WHERE PERIOD_YM = ? AND ID_BRANCH = 0');
                $st->execute([$ym]);
                $this->m->addMany('budget_income_plans', array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []));
            }
            $out['months'][$ym] = [
                'state' => $state,
                'target' => $target,
                'services_plan' => $income['services'] ?? null,
                'income' => !empty($income['ok']) ? 'ok' : (string)($income['error'] ?? 'skipped'),
            ];
        }
        $this->m->kv('budget.months', array_keys($out['months']));
    }
}
