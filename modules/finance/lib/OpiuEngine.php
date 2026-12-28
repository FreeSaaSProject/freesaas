<?php
declare(strict_types=1);

/**
 * RM-02: P&L engine — cash (ledger DPS) and accrual (procedures + spread DPS).
 * Direction axis = base_procedure_types via product.type_id / move ID_PROCEDURE_TYPE.
 */
final class OpiuEngine
{
    /**
     * Cash P&L — same math as legacy FinanceBalanceRepository::buildOpiu.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,array<int,float|string>> $odds
     * @return array<string,array<int,float|string>>
     */
    public static function buildCash(array $ctx, array $odds): array
    {
        $periods = $ctx['periods'];
        $periodLabels = $ctx['period_labels'];
        $typesIns = $ctx['types_ins'];
        $typesOuts = $ctx['types_outs'];
        $oddsOpiuCorr = $ctx['odds_opiu_corr'] ?? [];
        $fcr = $ctx['fund_credit_refill'] ?? [];
        $fdr = $ctx['fund_debit_refill'] ?? [];
        $fcrBm = $ctx['fund_credit_refill_money'] ?? [];
        $fdrBm = $ctx['fund_debit_refill_money'] ?? [];
        $destroy = $ctx['fund_by_destroy'] ?? [];

        $oddsOpiu = $odds;
        foreach ($oddsOpiuCorr as $tid => $byN) {
            $key = 't_' . $tid;
            foreach ($byN as $n => $corr) {
                if (!isset($oddsOpiu[$key][$n]) || !is_numeric($oddsOpiu[$key][$n])) {
                    $oddsOpiu[$key][$n] = 0.0;
                }
                $oddsOpiu[$key][$n] = (float)$oddsOpiu[$key][$n] + (float)$corr;
            }
        }
        // Refunds stay in cash P&L at the same signed amounts as ODDS.
        // Stripping only the refund leg (RM-01 demo #7482/#7483) left phantom revenue and broke A=L.

        $opiu = self::composeFromTypeAmounts(
            $ctx,
            $oddsOpiu,
            $fcr,
            $fdr,
            $fcrBm,
            $fdrBm,
            $destroy
        );
        self::applyOverrides($opiu, $ctx);
        return $opiu;
    }

    /**
     * Accrual P&L: procedure revenue replaces operating cash inflows;
     * DPS costs use accrual spread when set; refunds still excluded.
     *
     * @param array<string,mixed> $ctx
     * @param array<string,array<int,float|string>> $odds cash odds matrix (for non-revenue lines)
     * @return array{opiu:array<string,array<int,float|string>>,meta:array<string,mixed>}
     */
    public static function buildAccrual(array $ctx, array $odds): array
    {
        $periods = $ctx['periods'];
        $typesIns = $ctx['types_ins'];
        $onlyNs = isset($ctx['opiu_display_ns']) && is_array($ctx['opiu_display_ns'])
            ? array_map('intval', $ctx['opiu_display_ns'])
            : null;
        $procRev = self::procedureRevenueByPeriod($periods, (int)($ctx['branch_id'] ?? 0), $onlyNs);
        $spread = self::spreadDpsByPeriod($ctx);

        // Start from cash odds cells (refunds included, same as ODDS), then rewrite.
        $oddsOpiu = $odds;

        // Zero operating cash inflows (odds_type=1) — replaced by procedure revenue.
        foreach ($typesIns as $tid => $td) {
            if ((int)$td['odds_type'] !== 1) {
                continue;
            }
            if (!empty($td['exclude_pl']) || !empty($td['is_asset_sale']) || !empty($td['is_equity_cap'])) {
                continue;
            }
            $key = 't_' . $tid;
            foreach ($periods as $n => $_p) {
                if ((int)$n < 1) {
                    continue;
                }
                $oddsOpiu[$key][$n] = 0.0;
            }
        }

        // Types with accrual spread: clear cash timing, then inject monthly chunks.
        foreach ($spread['replaced_types'] as $tid => $_one) {
            $key = 't_' . (int)$tid;
            foreach ($periods as $n => $_p) {
                if ((int)$n >= 1) {
                    $oddsOpiu[$key][$n] = 0.0;
                }
            }
        }
        foreach ($spread['by_type'] as $tid => $byN) {
            $key = 't_' . (int)$tid;
            foreach ($byN as $n => $summ) {
                $oddsOpiu[$key][$n] = (float)($oddsOpiu[$key][$n] ?? 0.0) + (float)$summ;
            }
        }

        // Inject synthetic revenue into first operating income type label row via revenue aggregate only.
        $opiu = self::composeFromTypeAmounts(
            $ctx,
            $oddsOpiu,
            $ctx['fund_credit_refill'] ?? [],
            $ctx['fund_debit_refill'] ?? [],
            $ctx['fund_credit_refill_money'] ?? [],
            $ctx['fund_debit_refill_money'] ?? [],
            $ctx['fund_by_destroy'] ?? []
        );

        // Soft bonus P&L (no DPS): accrue contra-rev, spend release, breakage income.
        if (!class_exists('BonusFinance', false)
            && class_exists('ModuleManager', false)
            && ModuleManager::isEnabled('bonuses')
        ) {
            $bm = base_path('modules/bonuses/lib/BonusMovesRepository.php');
            $bf = base_path('modules/bonuses/lib/BonusFinance.php');
            if (is_file($bm)) {
                require_once $bm;
            }
            if (is_file($bf)) {
                require_once $bf;
            }
        }
        $bonusByN = [];
        if (class_exists('BonusFinance', false) && BonusFinance::tableReady()) {
            foreach ($periods as $n => $p) {
                if ((int)$n < 1) {
                    continue;
                }
                $s = (int)($p['start'] ?? 0);
                $e = (int)($p['end'] ?? 0);
                if ($s < 1 || $e <= $s) {
                    continue;
                }
                $bonusByN[(int)$n] = BonusFinance::periodEffects($s, $e);
            }
        }

        // Override revenue / ebitdas with procedure revenue (+ keep non-operating inflows already in moneyIn path).
        foreach ($periods as $n => $_p) {
            if ((int)$n < 1) {
                continue;
            }
            $accruedIn = (float)($procRev['total'][$n] ?? 0.0);
            // Classes 2 and 3 stay out of operating revenue (cash compose already skips them).
            $extraIn = 0.0;
            $bf = $bonusByN[(int)$n] ?? null;
            $bonusNet = 0.0;
            if (is_array($bf)) {
                // accrue − ; spend + ; breakage +
                $bonusNet = -(float)$bf['accrue'] + (float)$bf['spend'] + (float)$bf['breakage'];
            }
            $costs = (float)($opiu['costs'][$n] ?? 0.0);
            $opiu['revenue'][$n] = $accruedIn + $extraIn + $bonusNet;
            if (is_array($bf)) {
                $opiu['bonus_accrue'][$n] = -abs((float)$bf['accrue']);
                $opiu['bonus_spend'][$n] = abs((float)$bf['spend']);
                $opiu['bonus_breakage'][$n] = abs((float)$bf['breakage']);
            }
            $opiu['ebitdas'][$n] = (float)$opiu['revenue'][$n] + $costs;
            $opiu['ebitda'][$n] = $opiu['ebitdas'][$n];
            $opiu['ebit'][$n] = (float)$opiu['ebitda'][$n] + (float)($opiu['funds_pay'][$n] ?? 0.0);
            $opiu['invest_tot'][$n] = (float)$opiu['ebit'][$n]
                + (float)($opiu['invest_destroy'][$n] ?? 0.0)
                + (float)($opiu['invest_sale'][$n] ?? 0.0)
                + (float)($opiu['invest_accel'][$n] ?? 0.0);
            // Rebuild ebi / e from invest_tot + fin lines already stored.
            $fin = 0.0;
            foreach ($typesIns as $tid => $td) {
                if (!empty($td['is_equity_cap'])) {
                    continue;
                }
                if ((int)$td['odds_type'] === 3) {
                    $fin += (float)($opiu['t_' . $tid][$n] ?? 0.0);
                }
            }
            foreach ($ctx['types_outs'] as $tid => $td) {
                if ((int)$td['odds_type'] === 3 && empty($td['is_div'])) {
                    $fin += (float)($opiu['t_' . $tid][$n] ?? 0.0);
                }
            }
            $opiu['ebi'][$n] = (float)$opiu['invest_tot'][$n] + $fin;
            $divs = 0.0;
            foreach ($ctx['types_outs'] as $tid => $td) {
                if ((int)$td['odds_type'] === 3 && !empty($td['is_div'])) {
                    $divs += (float)($opiu['t_' . $tid][$n] ?? 0.0);
                }
            }
            $opiu['opiu_e'][$n] = (float)$opiu['ebi'][$n] + $divs;
        }

        if ($bonusByN !== []) {
            $opiu['bonus_accrue'][0] = t('finance.opiu.bonus_accrue');
            $opiu['bonus_spend'][0] = t('finance.opiu.bonus_spend');
            $opiu['bonus_breakage'][0] = t('finance.opiu.bonus_breakage');
        }

        self::applyOverrides($opiu, $ctx);

        return [
            'opiu' => $opiu,
            'meta' => [
                'mode' => 'accrual',
                'procedure_revenue' => $procRev['total'],
                'procedure_by_type' => $procRev['by_type'],
                'internal_skipped' => $procRev['internal_sum'],
                'bonuses' => $bonusByN,
            ],
        ];
    }

    /**
     * P&L by procedure_type — directions as rows, periods as columns (same axis as ODDS/P&L).
     *
     * @param array<string,mixed> $ctx
     * @param list<int> $displayNs period indexes to show (year slice)
     * @return array{
     *   directions:array<int,string>,
     *   summary:list<array{id:int,name:string,revenue:float,direct:float,allocated:float,contribution:float}>,
     *   revenue:array<string,array<int,float|string>>,
     *   contribution:array<string,array<int,float|string>>,
     *   meta:array<string,mixed>
     * }
     */
    public static function buildByDirection(array $ctx, array $displayNs = []): array
    {
        $periods = $ctx['periods'];
        $periodLabels = $ctx['period_labels'] ?? [];
        $onlyNs = isset($ctx['opiu_display_ns']) && is_array($ctx['opiu_display_ns'])
            ? array_map('intval', $ctx['opiu_display_ns'])
            : (isset($displayNs[0]) ? array_map('intval', $displayNs) : null);
        $procRev = self::procedureRevenueByPeriod($periods, (int)($ctx['branch_id'] ?? 0), $onlyNs);
        $typeNames = self::procedureTypeNames();
        $costByDir = self::dpsCostsByDirection($ctx);

        if ($displayNs === []) {
            foreach ($periods as $n => $_p) {
                if ((int)$n >= 1) {
                    $displayNs[] = (int)$n;
                }
            }
        }
        $useNs = array_values(array_map('intval', $displayNs));
        $payroll = OpiuPayrollDirection::build(
            $periods,
            $useNs,
            is_array($ctx['types_outs'] ?? null) ? $ctx['types_outs'] : [],
            (int)($ctx['branch_id'] ?? 0)
        );

        // Materials by COGS_MODE (norms|actual); signed negative like other costs.
        if (!class_exists('ProcedureTypeCogs', false)
            && class_exists('ModuleManager', false)
            && ModuleManager::isEnabled('procedures')
        ) {
            $pt = base_path('modules/procedures/lib/ProcedureTypesRepository.php');
            $pc = base_path('modules/procedures/lib/ProcedureTypeCogs.php');
            if (is_file($pt)) {
                require_once $pt;
            }
            if (is_file($pc)) {
                require_once $pc;
            }
        }
        $matByType = [];
        $matModes = [];
        $matIncomplete = false;
        if (class_exists('ProcedureTypeCogs', false)) {
            $branchId = (int)($ctx['branch_id'] ?? 0);
            foreach ($useNs as $n) {
                $p = $periods[$n] ?? null;
                if (!is_array($p)) {
                    continue;
                }
                $s = (int)($p['start'] ?? 0);
                $e = (int)($p['end'] ?? 0);
                if ($s < 1 || $e <= $s) {
                    continue;
                }
                $pack = ProcedureTypeCogs::materialsForPeriod($s, $e, $branchId > 0 ? $branchId : null);
                if (!empty($pack['incomplete'])) {
                    $matIncomplete = true;
                }
                foreach ($pack['modes'] as $tid => $mode) {
                    $matModes[(int)$tid] = (string)$mode;
                }
                foreach ($pack['by_type'] as $tid => $amt) {
                    $amt = (float)$amt;
                    if ($amt == 0.0) {
                        continue;
                    }
                    $matByType[(int)$tid][$n] = (float)($matByType[(int)$tid][$n] ?? 0.0) - abs($amt);
                }
            }
        }

        $dirs = [];
        foreach ($typeNames as $tid => $name) {
            $dirs[(int)$tid] = $name;
        }
        foreach ($procRev['by_type'] as $tid => $_byN) {
            $tid = (int)$tid;
            if ($tid < 1 || isset($dirs[$tid])) {
                continue;
            }
            $dirs[$tid] = '#' . $tid;
        }
        foreach ($costByDir as $tid => $_byN) {
            $tid = (int)$tid;
            if ($tid < 1 || isset($dirs[$tid])) {
                continue;
            }
            $dirs[$tid] = $typeNames[$tid] ?? ('#' . $tid);
        }
        foreach (array_keys($payroll['accrued_by_type']) as $tid) {
            $tid = (int)$tid;
            if ($tid < 1 || isset($dirs[$tid])) {
                continue;
            }
            $dirs[$tid] = $typeNames[$tid] ?? ('#' . $tid);
        }
        foreach (array_keys($payroll['burden_by_type']) as $tid) {
            $tid = (int)$tid;
            if ($tid < 1 || isset($dirs[$tid])) {
                continue;
            }
            $dirs[$tid] = $typeNames[$tid] ?? ('#' . $tid);
        }
        foreach (array_keys($matByType) as $tid) {
            $tid = (int)$tid;
            if ($tid < 1 || isset($dirs[$tid])) {
                continue;
            }
            $dirs[$tid] = $typeNames[$tid] ?? ('#' . $tid);
        }
        $dirs[0] = t('finance.opiu.direction_shared');

        $alloc = [];
        // Untagged writeoffs (type 0) → spread into typed materials by revenue share
        // (same axis as shared variable DPS). Residue stays on shared when rev=0.
        $sharedMatAllocated = 0.0;
        foreach ($periods as $n => $_p) {
            if ((int)$n < 1) {
                continue;
            }
            $revTotal = 0.0;
            foreach ($procRev['by_type'] as $tid => $byN) {
                if ((int)$tid < 1) {
                    continue;
                }
                $revTotal += (float)($byN[$n] ?? 0.0);
            }
            // All untagged DPS (variable + fixed) → typed directions by revenue share.
            // Shared row keeps a residue only when there is no typed revenue that month.
            $sharedPool = (float)($costByDir[0][$n]['variable'] ?? 0.0)
                + (float)($costByDir[0][$n]['fixed'] ?? 0.0);
            $sharedMat = (float)($matByType[0][$n] ?? 0.0);
            /** @var array<int,float> $matSlices */
            $matSlices = [];
            $bestTid = 0;
            $bestShare = -1.0;
            $distributedAlloc = 0.0;
            foreach ($dirs as $tid => $_name) {
                if ((int)$tid < 1) {
                    continue;
                }
                $share = $revTotal > 0.0 ? ((float)($procRev['by_type'][$tid][$n] ?? 0.0) / $revTotal) : 0.0;
                $slice = ($sharedPool != 0.0 && $share > 0.0) ? round($sharedPool * $share, 2) : 0.0;
                $alloc[$tid][$n] = $slice;
                $distributedAlloc += $slice;
                if ($share > $bestShare) {
                    $bestShare = $share;
                    $bestTid = $tid;
                }
                if ($sharedMat != 0.0 && $share > 0.0) {
                    $matSlices[$tid] = round($sharedMat * $share, 2);
                }
            }
            if ($sharedPool != 0.0 && $revTotal > 0.0 && $bestTid > 0) {
                $remAlloc = round($sharedPool - $distributedAlloc, 2);
                if ($remAlloc != 0.0) {
                    $alloc[$bestTid][$n] = round((float)$alloc[$bestTid][$n] + $remAlloc, 2);
                }
                $alloc[0][$n] = 0.0;
            } else {
                $alloc[0][$n] = $sharedPool;
            }
            if ($sharedMat != 0.0 && $matSlices !== [] && $bestTid > 0) {
                $distributed = array_sum($matSlices);
                $rem = round($sharedMat - $distributed, 2);
                if ($rem != 0.0) {
                    $matSlices[$bestTid] = round($matSlices[$bestTid] + $rem, 2);
                }
                foreach ($matSlices as $tid => $slice) {
                    $matByType[$tid][$n] = round((float)($matByType[$tid][$n] ?? 0.0) + $slice, 2);
                }
                $matByType[0][$n] = 0.0;
                $sharedMatAllocated += abs($sharedMat);
            } elseif ($sharedMat != 0.0) {
                // No typed revenue this period — keep on shared.
                $matByType[0][$n] = $sharedMat;
            }
        }

        $revenueMx = [];
        $contribMx = [];
        $revenueMx['period'][0] = t('finance.opiu.direction_axis');
        $contribMx['period'][0] = t('finance.opiu.direction_axis');
        foreach ($displayNs as $n) {
            $revenueMx['period'][$n] = (string)($periodLabels[$n] ?? (string)$n);
            $contribMx['period'][$n] = (string)($periodLabels[$n] ?? (string)$n);
        }

        $summary = [];
        foreach ($dirs as $tid => $name) {
            $tid = (int)$tid;
            $rowKey = 'd_' . $tid;
            $revenueMx[$rowKey][0] = $name;
            $contribMx[$rowKey][0] = $name;
            $sumRev = 0.0;
            $sumDirectDps = 0.0;
            $sumAccrued = 0.0;
            $sumBurden = 0.0;
            $sumMaterials = 0.0;
            $sumAlloc = 0.0;
            foreach ($displayNs as $n) {
                $n = (int)$n;
                if ($tid > 0) {
                    $rev = (float)($procRev['by_type'][$tid][$n] ?? 0.0);
                    $dps = (float)($costByDir[$tid][$n]['variable'] ?? 0.0)
                        + (float)($costByDir[$tid][$n]['fixed'] ?? 0.0);
                    $accrued = (float)($payroll['accrued_by_type'][$tid][$n] ?? 0.0);
                    $burden = (float)($payroll['burden_by_type'][$tid][$n] ?? 0.0);
                    $materials = (float)($matByType[$tid][$n] ?? 0.0);
                    $allocated = (float)($alloc[$tid][$n] ?? 0.0);
                } else {
                    $rev = (float)($procRev['by_type'][0][$n] ?? 0.0);
                    $dps = 0.0;
                    $accrued = (float)($payroll['shared'][$n] ?? 0.0);
                    $burden = (float)($payroll['burden_shared'][$n] ?? 0.0);
                    $materials = (float)($matByType[0][$n] ?? 0.0);
                    $allocated = (float)($alloc[0][$n] ?? 0.0);
                }
                $direct = $dps + $accrued + $burden + $materials;
                $contrib = $rev + $direct + $allocated;
                $revenueMx[$rowKey][$n] = $rev;
                $contribMx[$rowKey][$n] = $contrib;
                $sumRev += $rev;
                $sumDirectDps += $dps;
                $sumAccrued += $accrued;
                $sumBurden += $burden;
                $sumMaterials += $materials;
                $sumAlloc += $allocated;
            }
            $sumDirect = $sumDirectDps + $sumAccrued + $sumBurden + $sumMaterials;
            if ($sumRev == 0.0 && $sumDirect == 0.0 && $sumAlloc == 0.0) {
                // Drop empty directions including «shared» when nothing left to show.
                unset($revenueMx[$rowKey], $contribMx[$rowKey]);
                continue;
            }
            $summary[] = [
                'id' => $tid,
                'name' => $name,
                'revenue' => $sumRev,
                'direct' => $sumDirect,
                'direct_dps' => $sumDirectDps,
                'direct_accrued' => $sumAccrued,
                'direct_burden' => $sumBurden,
                'direct_materials' => $sumMaterials,
                'allocated' => $sumAlloc,
                'contribution' => $sumRev + $sumDirect + $sumAlloc,
                'cogs_mode' => (string)($matModes[$tid] ?? ''),
            ];
        }

        $gapSum = 0.0;
        $fotSum = 0.0;
        $taxSum = 0.0;
        $rangeFrom = 0;
        $rangeTo = 0;
        foreach ($useNs as $n) {
            $gapSum += (float)($payroll['gap'][$n] ?? 0.0);
            $fotSum += (float)($payroll['cash_fot'][$n] ?? 0.0);
            $taxSum += (float)($payroll['cash_tax'][$n] ?? 0.0);
            $p = $periods[$n] ?? null;
            if (!is_array($p)) {
                continue;
            }
            $s = (int)($p['start'] ?? 0);
            $e = (int)($p['end'] ?? 0);
            if ($s > 0 && ($rangeFrom < 1 || $s < $rangeFrom)) {
                $rangeFrom = $s;
            }
            if ($e > $rangeTo) {
                $rangeTo = $e;
            }
        }

        return [
            'directions' => $dirs,
            'summary' => $summary,
            'revenue' => $revenueMx,
            'contribution' => $contribMx,
            'meta' => [
                'by' => 'direction',
                'axis' => 'procedure_type',
                'layout' => 'direction_rows_period_cols',
                'range_from' => $rangeFrom,
                'range_to' => $rangeTo,
                'payroll' => [
                    'enabled' => !empty($payroll['enabled']),
                    'cash_fot' => $fotSum,
                    'cash_tax' => $taxSum,
                    'gap' => $gapSum,
                    'gap_by_period' => $payroll['gap'],
                ],
                'cogs' => [
                    'modes' => $matModes,
                    'incomplete' => $matIncomplete,
                    'shared_materials_allocated' => round($sharedMatAllocated, 2),
                ],
            ],
        ];
    }

    /**
     * Drill lines for a cell.
     *
     * @return list<array<string,mixed>>
     */
    public static function drill(string $mode, string $lineKey, int $periodStart, int $periodEnd, int $branchId = 0): array
    {
        if (preg_match('/^dir_rev_(\d+)$/', $lineKey, $m)) {
            return self::drillProcedures($periodStart, $periodEnd, $branchId, (int)$m[1]);
        }
        if (preg_match('/^dir_dps_(\d+)$/', $lineKey, $m)) {
            return self::drillMovesByProcedureType((int)$m[1], $periodStart, $periodEnd, $branchId);
        }
        if ($lineKey === 'revenue' && $mode === 'accrual') {
            return self::drillProcedures($periodStart, $periodEnd, $branchId, null);
        }
        if (preg_match('/^t_(\d+)$/', $lineKey, $m)) {
            return self::drillMoves((int)$m[1], $periodStart, $periodEnd, $branchId, $mode === 'accrual');
        }
        if ($lineKey === 'revenue' && $mode === 'cash') {
            return self::drillMovesOperatingIn($periodStart, $periodEnd, $branchId);
        }
        return [];
    }

    /**
     * @param array<string,mixed> $ctx
     * @param array<string,array<int,float|string>> $oddsOpiu
     * @param array<int,float> $fcr
     * @param array<int,float> $fdr
     * @param array<int,float> $fcrBm
     * @param array<int,float> $fdrBm
     * @param array<int,float> $destroy
     * @return array<string,array<int,float|string>>
     */
    private static function composeFromTypeAmounts(
        array $ctx,
        array $oddsOpiu,
        array $fcr,
        array $fdr,
        array $fcrBm,
        array $fdrBm,
        array $destroy
    ): array {
        $periods = $ctx['periods'];
        $periodLabels = $ctx['period_labels'];
        $typesIns = $ctx['types_ins'];
        $typesOuts = $ctx['types_outs'];

        $opiu = [];
        $opiu['period'][0] = t('finance.odds.period');
        $opiu['revenue'][0] = t('finance.opiu.revenue');
        $opiu['costs'][0] = t('finance.opiu.costs');
        $opiu['ebitdas'][0] = t('finance.opiu.ebitdas');
        $opiu['ebitda'][0] = t('finance.opiu.ebitda');
        $opiu['funds_pay'][0] = t('finance.opiu.funds');
        $opiu['ebit'][0] = t('finance.opiu.ebit');
        $opiu['invest_h'][0] = t('finance.opiu.invest_header');
        $opiu['invest_destroy'][0] = t('finance.opiu.invest_destroy');
        $opiu['invest_sale'][0] = t('finance.opiu.invest_sale');
        $opiu['invest_accel'][0] = t('finance.opiu.invest_accel');
        $opiu['invest_tot'][0] = t('finance.opiu.invest_total');
        $opiu['fin_h'][0] = t('finance.opiu.fin_header');
        foreach ($typesIns as $tid => $td) {
            if (!empty($td['is_equity_cap'])) {
                continue;
            }
            if ((int)$td['odds_type'] === 3) {
                $opiu['t_' . $tid][0] = $td['name'];
            }
        }
        foreach ($typesOuts as $tid => $td) {
            if ((int)$td['odds_type'] === 3 && empty($td['is_div'])) {
                $opiu['t_' . $tid][0] = $td['name'];
            }
        }
        $opiu['ebi'][0] = t('finance.opiu.ebi');
        foreach ($typesOuts as $tid => $td) {
            if ((int)$td['odds_type'] === 3 && !empty($td['is_div'])) {
                $opiu['t_' . $tid][0] = $td['name'];
            }
        }
        $opiu['opiu_e'][0] = t('finance.opiu.e');

        foreach ($periods as $n => $_p) {
            $opiu['period'][$n] = $periodLabels[$n];
            $moneyIn = 0.0;
            foreach ($typesIns as $tid => $td) {
                if (!self::countsInOperating($td, true)) {
                    continue;
                }
                $moneyIn += (float)($oddsOpiu['t_' . $tid][$n] ?? 0.0);
            }
            $moneyOut = 0.0;
            foreach ($typesOuts as $tid => $td) {
                if (!self::countsInOperating($td, false)) {
                    continue;
                }
                $moneyOut += (float)($oddsOpiu['t_' . $tid][$n] ?? 0.0);
            }
            $opiu['revenue'][$n] = $moneyIn;
            $opiu['costs'][$n] = $moneyOut;
            $opiu['ebitdas'][$n] = $moneyIn + $moneyOut;
            $opiu['ebitda'][$n] = $opiu['ebitdas'][$n];
            $opiu['funds_pay'][$n] = -((float)($fcr[$n] ?? 0.0) + (float)($fdr[$n] ?? 0.0));
            $opiu['ebit'][$n] = (float)$opiu['ebitda'][$n] + (float)$opiu['funds_pay'][$n];
            $opiu['invest_h'][$n] = '';
            $opiu['invest_destroy'][$n] = (float)($destroy[$n] ?? 0.0);
            $investSale = 0.0;
            foreach ($typesIns as $tid => $td) {
                if (!empty($td['is_asset_sale'])) {
                    $investSale += (float)($oddsOpiu['t_' . $tid][$n] ?? 0.0);
                }
            }
            $opiu['invest_sale'][$n] = $investSale;
            $opiu['invest_accel'][$n] = -((float)($fcrBm[$n] ?? 0.0) + (float)($fdrBm[$n] ?? 0.0));
            $opiu['invest_tot'][$n] = (float)$opiu['ebit'][$n]
                + (float)$opiu['invest_destroy'][$n]
                + (float)$opiu['invest_sale'][$n]
                + (float)$opiu['invest_accel'][$n];
            $opiu['fin_h'][$n] = '';
            $fin = 0.0;
            foreach ($typesIns as $tid => $td) {
                if (!empty($td['is_equity_cap'])) {
                    continue;
                }
                if ((int)$td['odds_type'] === 3) {
                    $v = (float)($oddsOpiu['t_' . $tid][$n] ?? 0.0);
                    $opiu['t_' . $tid][$n] = $v;
                    $fin += $v;
                }
            }
            foreach ($typesOuts as $tid => $td) {
                if ((int)$td['odds_type'] === 3 && empty($td['is_div'])) {
                    $v = (float)($oddsOpiu['t_' . $tid][$n] ?? 0.0);
                    $opiu['t_' . $tid][$n] = $v;
                    $fin += $v;
                }
            }
            $opiu['ebi'][$n] = (float)$opiu['invest_tot'][$n] + $fin;
            $divs = 0.0;
            foreach ($typesOuts as $tid => $td) {
                if ((int)$td['odds_type'] === 3 && !empty($td['is_div'])) {
                    $v = (float)($oddsOpiu['t_' . $tid][$n] ?? 0.0);
                    $opiu['t_' . $tid][$n] = $v;
                    $divs += $v;
                }
            }
            $opiu['opiu_e'][$n] = (float)$opiu['ebi'][$n] + $divs;
        }
        return $opiu;
    }

    /**
     * Operating P&L includes class 1 only. Investing and financing stay on cash flow
     * (and financing lines) even when EXCLUDE_PL is off.
     *
     * @param array<string,mixed> $td
     */
    private static function countsInOperating(array $td, bool $income): bool
    {
        if ((int)($td['odds_type'] ?? 1) !== 1) {
            return false;
        }
        if (!empty($td['exclude_pl'])) {
            return false;
        }
        if ($income && !empty($td['is_asset_sale'])) {
            return false;
        }
        return true;
    }

    /**
     * @param array<string,array<int,float|string>> $opiu
     * @param array<string,mixed> $ctx
     */
    private static function applyOverrides(array &$opiu, array $ctx): void
    {
        $periods = $ctx['periods'] ?? [];
        $branchId = (int)($ctx['branch_id'] ?? 0);
        $byN = OpiuOverridesRepository::byPeriodIndex(is_array($periods) ? $periods : [], $branchId);
        foreach ($byN as $n => $rows) {
            foreach ($rows as $row) {
                $key = $row['line_key'] !== '' ? $row['line_key'] : ('t_' . $row['type_id']);
                if ($row['type_id'] > 0) {
                    $key = 't_' . $row['type_id'];
                }
                if (!isset($opiu[$key]) || !is_array($opiu[$key])) {
                    $opiu[$key][0] = $key;
                }
                $opiu[$key][$n] = (float)($opiu[$key][$n] ?? 0.0) + (float)$row['summ'];
                if (!isset($opiu['_meta_overrides']) || !is_array($opiu['_meta_overrides'])) {
                    $opiu['_meta_overrides'] = [];
                }
                $opiu['_meta_overrides'][(int)$n] = (int)($opiu['_meta_overrides'][(int)$n] ?? 0) + 1;
            }
        }
    }

    /**
     * Strip internal meta keys from an P&L matrix before UI/export.
     *
     * @param array<string,array<int,float|string>|mixed> $opiu
     * @return array{matrix:array<string,array<int,float|string>>,override_counts:array<int,int>}
     */
    public static function splitMeta(array $opiu): array
    {
        $counts = [];
        if (isset($opiu['_meta_overrides']) && is_array($opiu['_meta_overrides'])) {
            foreach ($opiu['_meta_overrides'] as $n => $c) {
                $counts[(int)$n] = (int)$c;
            }
        }
        unset($opiu['_meta_overrides'], $opiu['_override_badge']);
        /** @var array<string,array<int,float|string>> $opiu */
        return ['matrix' => $opiu, 'override_counts' => $counts];
    }

    /**
     * @param array<int,array{start:int,end:int,Y?:int,m?:int}> $periods
     * @param list<int>|null $onlyNs Limit to these period indexes (display slice) — avoids scanning carry-forward years.
     * @return array{total:array<int,float>,by_type:array<int,array<int,float>>,internal_sum:array<int,float>}
     */
    private static function procedureRevenueByPeriod(array $periods, int $branchId = 0, ?array $onlyNs = null): array
    {
        $total = [];
        $byType = [];
        $internal = [];
        $useNs = [];
        foreach ($periods as $n => $_p) {
            if ((int)$n < 1) {
                continue;
            }
            if ($onlyNs !== null && !in_array((int)$n, $onlyNs, true)) {
                continue;
            }
            $useNs[] = (int)$n;
            $total[(int)$n] = 0.0;
            $internal[(int)$n] = 0.0;
        }
        if (!Database::tableExists('base_procedures') || $useNs === []) {
            return ['total' => $total, 'by_type' => $byType, 'internal_sum' => $internal];
        }

        $minStart = null;
        $maxEnd = null;
        $mapYm = [];
        $mapYear = [];
        foreach ($useNs as $n) {
            $p = $periods[$n];
            $s = (int)($p['start'] ?? 0);
            $e = (int)($p['end'] ?? 0);
            $y = (int)($p['Y'] ?? 0);
            $m = (int)($p['m'] ?? 0);
            $span = $e - $s;
            // YoY opening buckets span many months — do not flip the whole report to "yearly"
            // mode (that zeroed monthly chart/compare revenue under accrual).
            if ($span > (40 * 86400)) {
                if ($y > 0 && $span > (300 * 86400)) {
                    $mapYear[$y] = $n;
                }
                continue;
            }
            if ($minStart === null || $s < $minStart) {
                $minStart = $s;
            }
            if ($maxEnd === null || $e > $maxEnd) {
                $maxEnd = $e;
            }
            if ($y > 0 && $m >= 1 && $m <= 12) {
                $mapYm[sprintf('%04d-%02d', $y, $m)] = $n;
            }
        }
        $monthly = $mapYm !== [];
        if (!$monthly) {
            foreach ($useNs as $n) {
                $p = $periods[$n];
                $s = (int)($p['start'] ?? 0);
                $e = (int)($p['end'] ?? 0);
                if ($minStart === null || $s < $minStart) {
                    $minStart = $s;
                }
                if ($maxEnd === null || $e > $maxEnd) {
                    $maxEnd = $e;
                }
            }
        }
        if ($minStart === null || $maxEnd === null || $maxEnd <= $minStart) {
            return ['total' => $total, 'by_type' => $byType, 'internal_sum' => $internal];
        }

        // Aggregate in SQL — likespa has 100k+ procedure rows; row-by-row PHP was O(n×periods).
        $bucketExpr = $monthly
            ? 'FROM_UNIXTIME(p.DTSTART, \'%Y-%m\')'
            : 'YEAR(FROM_UNIXTIME(p.DTSTART))';
        $sql = 'SELECT COALESCE(g.type_id, 0) AS TYPE_ID,
                       SUM(CASE WHEN (p.`1C_ID` = 999 OR IFNULL(p.RESTORED, 0) > 0) THEN 0 ELSE p.SUMM END) AS REV,
                       SUM(CASE WHEN (p.`1C_ID` = 999 OR IFNULL(p.RESTORED, 0) > 0) THEN p.SUMM ELSE 0 END) AS INTERNAL_SUM,
                       ' . $bucketExpr . ' AS BUCKET
                FROM base_procedures p
                LEFT JOIN base_products g ON g.id = p.ID_GOOD
                WHERE p.DTSTART >= ? AND p.DTSTART < ? AND p.ENABLED = 1';
        $params = [$minStart, $maxEnd];
        if ($branchId > 0 && Database::columnExists('base_procedures', 'ID_BRANCH')) {
            $sql .= ' AND p.ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $sql .= ' GROUP BY BUCKET, TYPE_ID';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $typeId = (int)$r['TYPE_ID'];
            $rev = (float)$r['REV'];
            $intSum = (float)$r['INTERNAL_SUM'];
            if ($monthly) {
                $n = $mapYm[(string)$r['BUCKET']] ?? null;
            } else {
                $n = $mapYear[(int)$r['BUCKET']] ?? null;
            }
            if ($n === null) {
                continue;
            }
            if ($intSum != 0.0) {
                $internal[$n] = (float)($internal[$n] ?? 0.0) + $intSum;
            }
            if ($rev != 0.0) {
                $total[$n] = (float)($total[$n] ?? 0.0) + $rev;
                $byType[$typeId][$n] = (float)($byType[$typeId][$n] ?? 0.0) + $rev;
            }
        }

        // Do not add base_orders here: cashComplete = pipeline (not earned).
        // On conversion likespa/booking write procedures — that is the accrual SoT.
        self::addSoftCertSpendRevenue($total, $byType, $periods, $useNs, $minStart, $maxEnd, $monthly, $mapYm, $mapYear);

        return ['total' => $total, 'by_type' => $byType, 'internal_sum' => $internal];
    }

    /**
     * Accrual revenue: certificate redemptions (spend), not issue (prepaid cash).
     * Shared bucket (type 0) unless a future ref→type map exists.
     *
     * @param array<int,float> $total
     * @param array<int,array<int,float>> $byType
     * @param array<int,array{start:int,end:int,Y?:int,m?:int}> $periods
     * @param list<int> $useNs
     * @param array<string,int> $mapYm
     * @param array<int,int> $mapYear
     */
    private static function addSoftCertSpendRevenue(
        array &$total,
        array &$byType,
        array $periods,
        array $useNs,
        int $minStart,
        int $maxEnd,
        bool $monthly,
        array $mapYm,
        array $mapYear
    ): void {
        if (!Database::tableExists('base_certificate_ledger')) {
            return;
        }
        $csql = 'SELECT DT_CREATE AS DT, AMOUNT AS SUMM
                 FROM base_certificate_ledger
                 WHERE REASON = ? AND DT_CREATE >= ? AND DT_CREATE < ? AND AMOUNT > 0';
        $cst = Database::pdo()->prepare($csql);
        $cst->execute(['spend', $minStart, $maxEnd]);
        while ($r = $cst->fetch(PDO::FETCH_ASSOC)) {
            $n = self::periodIndexForTs((int)$r['DT'], $periods, $useNs, $monthly, $mapYm, $mapYear);
            if ($n === null) {
                continue;
            }
            $summ = abs((float)$r['SUMM']);
            $total[$n] = (float)($total[$n] ?? 0.0) + $summ;
            $byType[0][$n] = (float)($byType[0][$n] ?? 0.0) + $summ;
        }
    }

    /**
     * @param array<int,array{start:int,end:int,Y?:int,m?:int}> $periods
     * @param list<int> $useNs
     * @param array<string,int> $mapYm
     * @param array<int,int> $mapYear
     */
    private static function periodIndexForTs(
        int $ts,
        array $periods,
        array $useNs,
        bool $monthly,
        array $mapYm,
        array $mapYear
    ): ?int {
        if ($ts < 1) {
            return null;
        }
        if ($monthly) {
            $ym = date('Y-m', $ts);
            return $mapYm[$ym] ?? null;
        }
        $y = (int)date('Y', $ts);
        if (isset($mapYear[$y])) {
            return $mapYear[$y];
        }
        foreach ($useNs as $n) {
            $p = $periods[$n];
            if ($ts >= (int)$p['start'] && $ts < (int)$p['end']) {
                return $n;
            }
        }
        return null;
    }

    /**
     * Rebuild type×period amounts using accrual spread when ACCRUAL_MONTHS > 1.
     *
     * @param array<string,mixed> $ctx
     * @return array{by_type:array<int,array<int,float>>,replaced_types:array<int,int>}
     */
    private static function spreadDpsByPeriod(array $ctx): array
    {
        $periods = $ctx['periods'];
        $byType = [];
        $replaced = [];
        if (!Database::tableExists('base_account_moves')) {
            return ['by_type' => $byType, 'replaced_types' => $replaced];
        }
        $hasAccrual = Database::columnExists('base_account_moves', 'ACCRUAL_MONTHS');
        $flagSql = class_exists('EffectiveMovesSql', false)
            ? EffectiveMovesSql::moveFlagSelectSql()
            : '0 AS IS_SPLIT, 0 AS IS_REFUND, 0 AS ID_PROCEDURE_TYPE';
        $accSql = $hasAccrual
            ? ', ACCRUAL_MONTHS, DT_ACCRUAL_START, DT_ACCRUAL_END'
            : ', 0 AS ACCRUAL_MONTHS, 0 AS DT_ACCRUAL_START, 0 AS DT_ACCRUAL_END';
        $minStart = null;
        $maxEnd = null;
        foreach ($periods as $n => $p) {
            if ((int)$n < 1) {
                continue;
            }
            $s = (int)($p['start'] ?? 0);
            $e = (int)($p['end'] ?? 0);
            if ($minStart === null || $s < $minStart) {
                $minStart = $s;
            }
            if ($maxEnd === null || $e > $maxEnd) {
                $maxEnd = $e;
            }
        }
        // Look back ~24 months so multi-month spreads that start earlier can still land in window.
        $lookBack = ($minStart !== null) ? max(0, $minStart - (86400 * 31 * 24)) : 0;
        $sql = 'SELECT ID, DT, ID_TYPE, ID_ACCOUNT, ID_MOVEMENT_LINKED, DIRECTION, SUMM, ID_SUPPLIER, '
            . $flagSql . $accSql . '
             FROM base_account_moves
             WHERE DELETED = 0 AND UNCONFIRMED = 0';
        $params = [];
        if ($hasAccrual) {
            $sql .= ' AND ACCRUAL_MONTHS > 1';
        } else {
            return ['by_type' => $byType, 'replaced_types' => $replaced];
        }
        if ($lookBack > 0 && $maxEnd !== null) {
            $sql .= ' AND DT >= ? AND DT < ?';
            $params = [$lookBack, $maxEnd];
        }
        $sql .= ' ORDER BY DT ASC';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $splitIds = [];
        foreach ($rows as $r) {
            if ((int)($r['IS_SPLIT'] ?? 0) === 1) {
                $splitIds[] = (int)$r['ID'];
            }
        }
        $splitsBy = class_exists('EffectiveMovesSql', false)
            ? EffectiveMovesSql::splitsByMoveIds($splitIds)
            : [];

        foreach ($rows as $row) {
            if ((int)$row['ID_MOVEMENT_LINKED'] > 0) {
                continue;
            }
            $months = (int)($row['ACCRUAL_MONTHS'] ?? 0);
            if ($months <= 1) {
                continue;
            }
            $lines = class_exists('EffectiveMovesSql', false)
                ? EffectiveMovesSql::expandMove($row, $splitsBy[(int)$row['ID']] ?? null)
                : [[
                    'type_id' => (int)$row['ID_TYPE'],
                    'signed' => round((int)$row['DIRECTION'] * (float)$row['SUMM'], 2),
                    'is_refund' => (int)($row['IS_REFUND'] ?? 0),
                ]];
            $start = (int)($row['DT_ACCRUAL_START'] ?? 0);
            if ($start < 1) {
                $start = (int)$row['DT'];
            }
            $chunkN = max(1, $months);
            foreach ($lines as $line) {
                if (!empty($line['is_refund'])) {
                    continue;
                }
                $tid = (int)$line['type_id'];
                $replaced[$tid] = 1;
                $piece = round((float)$line['signed'] / $chunkN, 2);
                $remainder = (float)$line['signed'] - $piece * ($chunkN - 1);
                for ($i = 0; $i < $chunkN; $i++) {
                    $ts = strtotime('+' . $i . ' months', $start) ?: $start;
                    $amt = ($i === $chunkN - 1) ? $remainder : $piece;
                    foreach ($periods as $n => $p) {
                        if ((int)$n < 1) {
                            continue;
                        }
                        if ($ts >= (int)$p['start'] && $ts < (int)$p['end']) {
                            $byType[$tid][(int)$n] = (float)($byType[$tid][(int)$n] ?? 0.0) + $amt;
                            break;
                        }
                    }
                }
            }
        }
        return ['by_type' => $byType, 'replaced_types' => $replaced];
    }

    /**
     * @param array<string,mixed> $ctx
     * @return array<int,array<int,array{variable:float,fixed:float}>>
     */
    private static function dpsCostsByDirection(array $ctx): array
    {
        $periods = $ctx['periods'];
        $typesOuts = $ctx['types_outs'] ?? [];
        $out = [];
        if (!Database::tableExists('base_account_moves')) {
            return $out;
        }
        $flagSql = class_exists('EffectiveMovesSql', false)
            ? EffectiveMovesSql::moveFlagSelectSql()
            : '0 AS IS_SPLIT, 0 AS IS_REFUND, 0 AS ID_PROCEDURE_TYPE';
        $minStart = null;
        $maxEnd = null;
        foreach ($periods as $n => $p) {
            if ((int)$n < 1) {
                continue;
            }
            $s = (int)($p['start'] ?? 0);
            $e = (int)($p['end'] ?? 0);
            if ($minStart === null || $s < $minStart) {
                $minStart = $s;
            }
            if ($maxEnd === null || $e > $maxEnd) {
                $maxEnd = $e;
            }
        }
        $sql = 'SELECT ID, DT, ID_TYPE, ID_ACCOUNT, ID_MOVEMENT_LINKED, DIRECTION, SUMM, '
            . $flagSql . '
             FROM base_account_moves
             WHERE DELETED = 0 AND UNCONFIRMED = 0 AND DIRECTION < 0';
        $params = [];
        if ($minStart !== null && $maxEnd !== null && $maxEnd > $minStart) {
            $sql .= ' AND DT >= ? AND DT < ?';
            $params = [$minStart, $maxEnd];
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $splitIds = [];
        foreach ($rows as $r) {
            if ((int)($r['IS_SPLIT'] ?? 0) === 1) {
                $splitIds[] = (int)$r['ID'];
            }
        }
        $splitsBy = class_exists('EffectiveMovesSql', false)
            ? EffectiveMovesSql::splitsByMoveIds($splitIds)
            : [];
        foreach ($rows as $row) {
            if ((int)$row['ID_MOVEMENT_LINKED'] > 0) {
                continue;
            }
            if ((int)($row['IS_REFUND'] ?? 0) === 1) {
                continue;
            }
            $dt = (int)$row['DT'];
            $dirId = (int)($row['ID_PROCEDURE_TYPE'] ?? 0);
            $lines = class_exists('EffectiveMovesSql', false)
                ? EffectiveMovesSql::expandMove($row, $splitsBy[(int)$row['ID']] ?? null)
                : [[
                    'type_id' => (int)$row['ID_TYPE'],
                    'signed' => round((int)$row['DIRECTION'] * (float)$row['SUMM'], 2),
                    'procedure_type_id' => $dirId,
                    'is_refund' => 0,
                ]];
            foreach ($lines as $line) {
                if (!empty($line['is_refund'])) {
                    continue;
                }
                $tid = (int)$line['type_id'];
                $td = $typesOuts[$tid] ?? null;
                if ($td && !self::countsInOperating($td, false)) {
                    continue;
                }
                // Cash FOT payouts + employer tax burden: not DPS-direct on directions —
                // Accrued% and Burden×share come from OpiuPayrollDirection instead.
                if ($td && OpiuPayrollDirection::isPayrollDpsType($td)) {
                    continue;
                }
                // Stock purchase DPS (act_in): inventory/cash timing, not service COGS.
                if (class_exists('ProcedureTypeCogs', false)
                    && ProcedureTypeCogs::isPurchaseMoveType((int)($line['type_id'] ?? $tid))
                ) {
                    continue;
                }
                $cat = (int)($line['procedure_type_id'] ?? $dirId);
                $isVar = $td && (int)($td['odds_type'] ?? 1) === 1;
                foreach ($periods as $n => $p) {
                    if ((int)$n < 1) {
                        continue;
                    }
                    if ($dt < (int)$p['start'] || $dt >= (int)$p['end']) {
                        continue;
                    }
                    if (!isset($out[$cat][(int)$n])) {
                        $out[$cat][(int)$n] = ['variable' => 0.0, 'fixed' => 0.0];
                    }
                    if ($isVar) {
                        $out[$cat][(int)$n]['variable'] += (float)$line['signed'];
                    } else {
                        $out[$cat][(int)$n]['fixed'] += (float)$line['signed'];
                    }
                    break;
                }
            }
        }
        return $out;
    }

    /** @return array<int,string> */
    private static function procedureTypeNames(): array
    {
        if (class_exists('ProcedureTypesRepository', false)) {
            return ProcedureTypesRepository::names();
        }
        if (!Database::tableExists('base_procedure_types')) {
            return [];
        }
        $out = [];
        foreach (Database::pdo()->query('SELECT ID, TYPE FROM base_procedure_types ORDER BY TYPE') as $r) {
            $out[(int)$r['ID']] = (string)$r['TYPE'];
        }
        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function drillProcedures(int $start, int $end, int $branchId, ?int $procedureTypeId = null): array
    {
        if (!Database::tableExists('base_procedures') || $end <= $start) {
            return [];
        }
        $hasTypeCol = Database::columnExists('base_procedures', 'TYPE');
        $typeExpr = $hasTypeCol
            ? 'COALESCE(NULLIF(p.TYPE, 0), g.type_id, 0)'
            : 'COALESCE(g.type_id, 0)';
        $sql = 'SELECT p.ID, p.DTSTART, p.SUMM, p.ID_GOOD, p.`1C_ID` AS ONEC_ID, p.RESTORED,
                       COALESCE(g.name, \'\') AS GOOD_NAME, ' . $typeExpr . ' AS TYPE_ID
                FROM base_procedures p
                LEFT JOIN base_products g ON g.id = p.ID_GOOD
                WHERE p.DTSTART >= ? AND p.DTSTART < ? AND p.ENABLED = 1
                  AND (p.RESTORED IS NULL OR p.RESTORED = 0)
                  AND (p.`1C_ID` IS NULL OR p.`1C_ID` <> 999)';
        $params = [$start, $end];
        if ($procedureTypeId !== null && $procedureTypeId > 0) {
            $sql .= ' AND (' . $typeExpr . ') = ?';
            $params[] = $procedureTypeId;
        }
        if ($branchId > 0 && Database::columnExists('base_procedures', 'ID_BRANCH')) {
            $sql .= ' AND p.ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $sql .= ' ORDER BY p.DTSTART ASC, p.ID ASC LIMIT 500';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = [
                'kind' => 'procedure',
                'id' => (int)$r['ID'],
                'dt' => (int)$r['DTSTART'],
                'summ' => (float)$r['SUMM'],
                'label' => (string)$r['GOOD_NAME'],
                'type_id' => (int)$r['TYPE_ID'],
                'href' => '/procedures/' . (int)$r['ID'] . '/edit',
            ];
        }
        return $out;
    }

    /**
     * Expense DPS tagged with P&L direction (ID_PROCEDURE_TYPE), excluding payroll types.
     *
     * @return list<array<string,mixed>>
     */
    private static function drillMovesByProcedureType(int $procedureTypeId, int $start, int $end, int $branchId): array
    {
        if (
            !Database::tableExists('base_account_moves')
            || $end <= $start
            || !Database::columnExists('base_account_moves', 'ID_PROCEDURE_TYPE')
        ) {
            return [];
        }
        $fotCol = Database::columnExists('base_account_move_types', 'FOT_KIND')
            ? ', COALESCE(t.FOT_KIND, 0) AS FOT_KIND'
            : ', 0 AS FOT_KIND';
        $burdenCol = Database::columnExists('base_account_move_types', 'IS_PAYROLL_BURDEN')
            ? ', COALESCE(t.IS_PAYROLL_BURDEN, 0) AS IS_PAYROLL_BURDEN'
            : ', 0 AS IS_PAYROLL_BURDEN';
        $sql = 'SELECT m.ID, m.DT, m.SUMM, m.DIRECTION, m.DESCR, m.ID_TYPE, m.ID_PROCEDURE_TYPE,
                       COALESCE(t.NAME, \'\') AS TYPE_NAME,
                       COALESCE(t.EXCLUDE_PL, 0) AS EXCLUDE_PL,
                       COALESCE(t.ID_TYPE, 1) AS ODDS_TYPE'
            . $fotCol . $burdenCol . '
                FROM base_account_moves m
                LEFT JOIN base_account_move_types t ON t.ID = m.ID_TYPE
                WHERE m.DELETED = 0 AND m.UNCONFIRMED = 0 AND m.DIRECTION < 0
                  AND m.ID_MOVEMENT_LINKED = 0 AND m.DT >= ? AND m.DT < ?
                  AND m.ID_PROCEDURE_TYPE = ?';
        $params = [$start, $end, max(0, $procedureTypeId)];
        if (Database::columnExists('base_account_moves', 'IS_REFUND')) {
            $sql .= ' AND m.IS_REFUND = 0';
        }
        $sql .= ' ORDER BY m.DT ASC, m.ID ASC LIMIT 500';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            if ((int)($r['EXCLUDE_PL'] ?? 0) > 0 || (int)($r['ODDS_TYPE'] ?? 1) !== 1) {
                continue;
            }
            if ((int)($r['FOT_KIND'] ?? 0) > 0 || (int)($r['IS_PAYROLL_BURDEN'] ?? 0) > 0) {
                continue;
            }
            $typeName = trim((string)($r['TYPE_NAME'] ?? ''));
            $descr = trim((string)($r['DESCR'] ?? ''));
            $label = $typeName !== '' ? $typeName : ('#' . (int)$r['ID_TYPE']);
            if ($descr !== '') {
                $label .= ' — ' . $descr;
            }
            $out[] = [
                'kind' => 'move',
                'id' => (int)$r['ID'],
                'dt' => (int)$r['DT'],
                'summ' => round((int)$r['DIRECTION'] * (float)$r['SUMM'], 2),
                'label' => $label,
                'href' => '/ledger/moves/' . (int)$r['ID'] . '/edit',
            ];
        }
        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function drillMoves(int $typeId, int $start, int $end, int $branchId, bool $accrual): array
    {
        if (!Database::tableExists('base_account_moves') || $typeId < 1) {
            return [];
        }
        $sql = 'SELECT m.ID, m.DT, m.SUMM, m.DIRECTION, m.DESCR, m.ID_ACCOUNT
                FROM base_account_moves m
                WHERE m.DELETED = 0 AND m.UNCONFIRMED = 0 AND m.ID_TYPE = ?
                  AND m.ID_MOVEMENT_LINKED = 0 AND m.DT >= ? AND m.DT < ?';
        $params = [$typeId, $start, $end];
        if (Database::columnExists('base_account_moves', 'IS_REFUND')) {
            $sql .= ' AND m.IS_REFUND = 0';
        }
        $sql .= ' ORDER BY m.DT ASC, m.ID ASC LIMIT 500';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = [
                'kind' => 'move',
                'id' => (int)$r['ID'],
                'dt' => (int)$r['DT'],
                'summ' => round((int)$r['DIRECTION'] * (float)$r['SUMM'], 2),
                'label' => (string)$r['DESCR'],
                'href' => '/ledger/moves/' . (int)$r['ID'] . '/edit',
                'accrual_note' => $accrual ? 'cash_dt' : '',
            ];
        }
        return $out;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function drillMovesOperatingIn(int $start, int $end, int $branchId): array
    {
        if (!Database::tableExists('base_account_moves') || !Database::tableExists('base_account_move_types')) {
            return [];
        }
        $sql = 'SELECT m.ID, m.DT, m.SUMM, m.DIRECTION, m.DESCR, m.ID_TYPE
                FROM base_account_moves m
                INNER JOIN base_account_move_types t ON t.ID = m.ID_TYPE
                WHERE m.DELETED = 0 AND m.UNCONFIRMED = 0 AND m.DIRECTION > 0
                  AND m.ID_MOVEMENT_LINKED = 0 AND t.ID_TYPE = 1
                  AND m.DT >= ? AND m.DT < ?
                ORDER BY m.DT ASC LIMIT 500';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$start, $end]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = [
                'kind' => 'move',
                'id' => (int)$r['ID'],
                'dt' => (int)$r['DT'],
                'summ' => (float)$r['SUMM'],
                'label' => (string)$r['DESCR'],
                'href' => '/ledger/moves/' . (int)$r['ID'] . '/edit',
            ];
        }
        return $out;
    }
}
