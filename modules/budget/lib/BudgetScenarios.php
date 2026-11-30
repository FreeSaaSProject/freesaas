<?php
declare(strict_types=1);

/**
 * Pessimistic / Basic / Optimistic plan variants from the averaged analytics. Variable articles keep their
 * share of revenue; fixed articles hold their monthly sum, so their share falls when revenue grows.
 */
final class BudgetScenarios
{
    public const VARIANTS = ['pess', 'base', 'opt'];

    /**
     * @param array<string,mixed> $an result of BudgetAnalytics::compute()
     * @param ?float $shiftPct revenue shift of pess/opt, % (null = setting variant_shift_pct)
     * @param ?float $baseRevenue base revenue of the plan; null = averaged history
     * @return array<string,array{key:string,revenue:float,factor:float,cost:float,profit:float,profit_pct:float,lines:array<int,array{pct:float,amount:float}>}>
     */
    public static function variants(array $an, ?float $shiftPct = null, ?float $baseRevenue = null): array
    {
        $shift = $shiftPct ?? BudgetSettings::variantShiftPct();
        $factors = ['pess' => 1.0 - $shift / 100.0, 'base' => 1.0, 'opt' => 1.0 + $shift / 100.0];
        $revBase = $baseRevenue ?? (float)($an['revenue_avg'] ?? 0);
        $out = [];
        foreach ($factors as $key => $f) {
            $rev = round($revBase * $f, 2);
            $lines = [];
            $cost = 0.0;
            foreach ((array)($an['rows'] ?? []) as $row) {
                $aid = (int)$row['article_id'];
                if ((string)$row['behavior'] === 'fixed') {
                    $amount = (float)$row['avg'];
                    $pct = $rev > 0 ? round(100.0 * $amount / $rev, 2) : 0.0;
                } else {
                    $pct = (float)$row['pct'];
                    $amount = round($rev * $pct / 100.0, 2);
                }
                $lines[$aid] = ['pct' => $pct, 'amount' => round($amount, 2)];
                $cost += $amount;
            }
            $profit = round($rev - $cost, 2);
            $out[$key] = [
                'key' => $key,
                'revenue' => $rev,
                'factor' => round($f, 4),
                'cost' => round($cost, 2),
                'profit' => $profit,
                'profit_pct' => $rev > 0 ? round(100.0 * $profit / $rev, 2) : 0.0,
                'lines' => $lines,
            ];
        }
        return $out;
    }
}
