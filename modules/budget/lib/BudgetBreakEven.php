<?php
declare(strict_types=1);

/**
 * Break-even of a plan month: fixed cost F = Σ planned sums of the articles that hold their sum («fixed»),
 * variable share v = Σ percent of the articles that keep their share of revenue («var»),
 * BE revenue = F / (1 − v); with a target profit P: (F + P) / (1 − v).
 * Kinds listed in `be_exclude_kinds` (default capex, own) stay out; `budget.be.classify` may override per article.
 */
final class BudgetBreakEven
{
    /**
     * @return array{
     *   ok:bool,period_ym:string,branch_id:int,target_revenue:float,be_revenue:float,fixed_opex:float,var_pct:float,
     *   target_profit:float,be_revenue_with_profit:float,lines:list<array<string,mixed>>
     * }
     */
    public static function snapshot(?string $periodYm = null, int $branchId = 0): array
    {
        $out = [
            'ok' => false,
            'period_ym' => '',
            'branch_id' => $branchId,
            'target_revenue' => 0.0,
            'be_revenue' => 0.0,
            'fixed_opex' => 0.0,
            'var_pct' => 0.0,
            'target_profit' => 0.0,
            'be_revenue_with_profit' => 0.0,
            'lines' => [],
        ];
        if (!BudgetPlan::ready()) {
            return $out;
        }
        if ($periodYm === null || !preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            $periodYm = self::latestPlannedMonth($branchId);
        }
        $plan = $periodYm !== '' ? BudgetPlan::find($periodYm, $branchId) : null;
        if ($plan === null) {
            return $out;
        }
        $context = ['ym' => $periodYm, 'branch_id' => $branchId, 'scope' => 'be'];
        $out['period_ym'] = $periodYm;
        $target = (float)$plan['target_revenue'];
        $out['target_revenue'] = $target;
        $profitTarget = max(0.0, (float)BudgetSettings::get('be_target_profit', $context));
        $out['target_profit'] = $profitTarget;
        $exclude = (array)BudgetSettings::get('be_exclude_kinds', $context);
        $articles = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            $articles[(int)$a['id']] = $a;
        }
        $fixed = 0.0;
        $var = 0.0;
        foreach ($plan['lines'] as $aid => $ln) {
            $art = $articles[$aid] ?? null;
            if ($art === null || (string)$art['kind'] === 'rev') {
                continue;
            }
            $mode = (string)($ln['mode'] ?? 'pct') === 'amount' ? 'amount' : 'pct';
            $amount = $mode === 'amount'
                ? round((float)$ln['amount'], 2)
                : round($target * (float)$ln['pct'] / 100.0, 2);
            $isFixed = (string)($art['behavior'] ?? 'var') === 'fixed';
            $cls = EventBus::emit('budget.be.classify', [
                'article' => $art,
                'is_fixed' => $isFixed,
                'is_variable' => !$isFixed,
                'include' => !in_array((string)$art['kind'], $exclude, true),
                'context' => $context,
            ]);
            $cls = is_array($cls) ? $cls : [];
            $isFixed = (bool)($cls['is_fixed'] ?? $isFixed);
            $isVar = (bool)($cls['is_variable'] ?? !$isFixed);
            $include = (bool)($cls['include'] ?? true);
            if ($include && $isFixed) {
                $fixed += $amount;
            } elseif ($include && $isVar) {
                $var += (float)$ln['pct'];
            }
            $out['lines'][] = [
                'article_id' => (int)$aid,
                'article_name' => (string)$art['name'],
                'kind' => (string)$art['kind'],
                'behavior' => $isFixed ? 'fixed' : 'var',
                'mode' => $mode,
                'pct' => (float)$ln['pct'],
                'amount' => $amount,
                'included' => $include && ($isFixed || $isVar),
            ];
        }
        $out['fixed_opex'] = round($fixed, 2);
        $out['var_pct'] = round($var, 2);
        if ($target > 0 && $var < 100.0) {
            $out['be_revenue'] = round($fixed / (1.0 - $var / 100.0), 2);
            $out['be_revenue_with_profit'] = round(($fixed + $profitTarget) / (1.0 - $var / 100.0), 2);
            $out['ok'] = true;
        }
        return $out;
    }

    /** Latest plan month not later than the current one (or the earliest one when all are in the future). */
    public static function latestPlannedMonth(int $branchId = 0): string
    {
        $months = BudgetPlan::plannedMonths($branchId);
        if ($months === []) {
            return '';
        }
        $cur = date('Y-m');
        $best = '';
        foreach ($months as $ym) {
            if ($ym <= $cur) {
                $best = $ym;
            }
        }
        return $best !== '' ? $best : $months[0];
    }
}
