<?php
declare(strict_types=1);

/**
 * Direct payroll for P&L by procedure_type:
 * Accrued commission (rates × procedures) + employer burden (IS_PAYROLL_BURDEN) pro-rata.
 * Cash FOT_KIND payouts are excluded from direction DPS and only used for Gap reconciliation.
 */
final class OpiuPayrollDirection
{
    /**
     * @param array<int,array{start:int,end:int,Y?:int,m?:int}> $periods
     * @param list<int> $useNs
     * @param array<int,array<string,mixed>> $typesOuts
     * @return array{
     *   accrued_by_type:array<int,array<int,float>>,
     *   shared:array<int,float>,
     *   burden_by_type:array<int,array<int,float>>,
     *   burden_shared:array<int,float>,
     *   cash_fot:array<int,float>,
     *   cash_tax:array<int,float>,
     *   gap:array<int,float>,
     *   enabled:bool
     * }
     */
    public static function build(array $periods, array $useNs, array $typesOuts, int $branchId = 0): array
    {
        $empty = [
            'accrued_by_type' => [],
            'shared' => [],
            'burden_by_type' => [],
            'burden_shared' => [],
            'cash_fot' => [],
            'cash_tax' => [],
            'gap' => [],
            'enabled' => false,
        ];
        foreach ($useNs as $n) {
            $empty['shared'][$n] = 0.0;
            $empty['burden_shared'][$n] = 0.0;
            $empty['cash_fot'][$n] = 0.0;
            $empty['cash_tax'][$n] = 0.0;
            $empty['gap'][$n] = 0.0;
        }

        $accrued = self::accruedByType($periods, $useNs, $branchId);
        $cash = self::cashPayrollByPeriod($periods, $useNs, $typesOuts);
        $enabled = $accrued['enabled'] || $cash['has_tax'] || $cash['has_fot'];

        $burdenByType = [];
        $burdenShared = $empty['burden_shared'];
        foreach ($useNs as $n) {
            $typedMag = 0.0;
            foreach ($accrued['by_type'] as $tid => $byN) {
                $typedMag += abs((float)($byN[$n] ?? 0.0));
            }
            $sharedMag = abs((float)($accrued['shared'][$n] ?? 0.0));
            $allMag = $typedMag + $sharedMag;
            $tax = (float)($cash['tax'][$n] ?? 0.0);
            if ($allMag <= 0.0 || $tax == 0.0) {
                if ($tax != 0.0) {
                    $burdenShared[$n] = $tax;
                }
                continue;
            }
            foreach ($accrued['by_type'] as $tid => $byN) {
                $mag = abs((float)($byN[$n] ?? 0.0));
                if ($mag <= 0.0) {
                    continue;
                }
                $burdenByType[$tid][$n] = $tax * ($mag / $allMag);
            }
            if ($sharedMag > 0.0) {
                $burdenShared[$n] = $tax * ($sharedMag / $allMag);
            }
        }

        $gap = [];
        foreach ($useNs as $n) {
            $accruedMag = abs((float)($accrued['shared'][$n] ?? 0.0));
            foreach ($accrued['by_type'] as $tid => $byN) {
                $accruedMag += abs((float)($byN[$n] ?? 0.0));
            }
            // CashFot is signed (usually ≤0); Accrued stored as cost ≤0 → Gap = CashFot - Accrued.
            $fot = (float)($cash['fot'][$n] ?? 0.0);
            $accruedSigned = -(($accruedMag));
            $gap[$n] = round($fot - $accruedSigned, 2);
        }

        return [
            'accrued_by_type' => $accrued['by_type'],
            'shared' => $accrued['shared'],
            'burden_by_type' => $burdenByType,
            'burden_shared' => $burdenShared,
            'cash_fot' => $cash['fot'],
            'cash_tax' => $cash['tax'],
            'gap' => $gap,
            'enabled' => $enabled,
        ];
    }

    public static function isPayrollDpsType(array $td): bool
    {
        return (int)($td['fot_kind'] ?? 0) > 0 || !empty($td['is_payroll_burden']);
    }

    /**
     * @param list<int> $userIds
     * @return array<int,true> user id => true when IS_HIDDEN (equipment)
     */
    private static function hiddenUserIds(array $userIds): array
    {
        $out = [];
        if ($userIds === [] || !Database::tableExists('base_users')
            || !Database::columnExists('base_users', 'IS_HIDDEN')
        ) {
            return $out;
        }
        $ids = [];
        foreach ($userIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return $out;
        }
        $ids = array_values($ids);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "SELECT id FROM base_users WHERE id IN ($ph) AND IS_HIDDEN > 0"
        );
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $out[(int)$id] = true;
        }
        return $out;
    }

    /**
     * @param array<int,array{start:int,end:int,Y?:int,m?:int}> $periods
     * @param list<int> $useNs
     * @return array{by_type:array<int,array<int,float>>,shared:array<int,float>,enabled:bool}
     */
    private static function accruedByType(array $periods, array $useNs, int $branchId): array
    {
        $byType = [];
        $shared = [];
        foreach ($useNs as $n) {
            $shared[$n] = 0.0;
        }
        if (
            !ModuleManager::isEnabled('rates')
            || !class_exists('RatesRepository', false)
            || !Database::tableExists('base_procedures')
            || !Database::tableExists('base_procent_history')
        ) {
            return ['by_type' => $byType, 'shared' => $shared, 'enabled' => false];
        }

        $idx = self::periodMonthIndex($periods, $useNs);
        $mapYm = $idx['map_ym'];
        if ($mapYm === []) {
            return ['by_type' => $byType, 'shared' => $shared, 'enabled' => false];
        }

        $hasTypeCol = Database::columnExists('base_procedures', 'TYPE');
        $hasBranch = $branchId > 0 && Database::columnExists('base_procedures', 'ID_BRANCH');
        $typeExpr = $hasTypeCol
            ? ' COALESCE(NULLIF(p.TYPE, 0), g.type_id, 0) AS TYPE_ID'
            : ' COALESCE(g.type_id, 0) AS TYPE_ID';
        // Month-by-month: yearly «all years» view must not load every procedure into RAM.
        $any = false;
        $hiddenOps = [];
        ksort($mapYm);
        foreach ($mapYm as $ym => $n) {
            $parts = explode('-', $ym);
            $yy = (int)($parts[0] ?? 0);
            $mm = (int)($parts[1] ?? 0);
            if ($yy < 1 || $mm < 1) {
                continue;
            }
            $ms = (int)(mktime(0, 0, 0, $mm, 1, $yy) ?: 0);
            $me = (int)(mktime(0, 0, 0, $mm + 1, 1, $yy) ?: 0);
            if ($ms < 1 || $me <= $ms) {
                continue;
            }
            $sql = 'SELECT p.DTSTART, p.SUMM, p.ID_OPERATOR, p.ID_ADMIN,' . $typeExpr . '
                      FROM base_procedures p
                 LEFT JOIN base_products g ON g.id = p.ID_GOOD
                     WHERE p.DTSTART >= ? AND p.DTSTART < ?';
            $params = [$ms, $me];
            if ($hasBranch) {
                $sql .= ' AND p.ID_BRANCH = ?';
                $params[] = $branchId;
            }
            $st = Database::pdo()->prepare($sql);
            $st->execute($params);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
            if ($rows === []) {
                continue;
            }
            $any = true;
            $opIds = [];
            foreach ($rows as $r) {
                $oid = (int)$r['ID_OPERATOR'];
                $aid = (int)$r['ID_ADMIN'];
                if ($oid > 0) {
                    $opIds[$oid] = $oid;
                }
                if ($aid > 0) {
                    $opIds[$aid] = $aid;
                }
            }
            $opIds = array_values($opIds);
            // Equipment pseudo-staff (fish/chairs): IS_HIDDEN — skip operator %; keep admin terminal %.
            foreach (self::hiddenUserIds($opIds) as $hid => $_t) {
                $hiddenOps[$hid] = true;
            }
            $mid = (int)(mktime(12, 0, 0, $mm, 15, $yy) ?: time());
            $ratesMap = RatesRepository::latestForOperators($opIds, $mid);
            foreach ($rows as $r) {
                $typeId = (int)$r['TYPE_ID'];
                $summ = (float)$r['SUMM'];
                $oid = (int)$r['ID_OPERATOR'];
                if (
                    $oid > 0
                    && !isset($hiddenOps[$oid])
                    && isset($ratesMap[$oid])
                    && $typeId > 0
                ) {
                    $content = is_array($ratesMap[$oid]['content'] ?? null) ? $ratesMap[$oid]['content'] : [];
                    $rate = (float)str_replace(',', '.', (string)($content[$typeId] ?? $content[(string)$typeId] ?? 0));
                    $acc = round($summ * $rate);
                    if ($acc != 0.0) {
                        $byType[$typeId][$n] = (float)($byType[$typeId][$n] ?? 0.0) - abs($acc);
                    }
                }
                $aid = (int)$r['ID_ADMIN'];
                if ($aid > 0 && isset($ratesMap[$aid]) && $typeId > 0) {
                    $contentT = is_array($ratesMap[$aid]['content_terminal'] ?? null)
                        ? $ratesMap[$aid]['content_terminal']
                        : [];
                    $rateT = (float)str_replace(',', '.', (string)($contentT[$typeId] ?? $contentT[(string)$typeId] ?? 0));
                    if ($rateT != 2.0) {
                        $accT = round($summ * $rateT);
                        if ($accT != 0.0) {
                            $byType[$typeId][$n] = (float)($byType[$typeId][$n] ?? 0.0) - abs($accT);
                        }
                    }
                }
            }
            unset($rows, $ratesMap);
        }

        return ['by_type' => $byType, 'shared' => $shared, 'enabled' => $any];
    }

    /**
     * @param array<int,array{start:int,end:int,Y?:int,m?:int}> $periods
     * @param list<int> $useNs
     * @param array<int,array<string,mixed>> $typesOuts
     * @return array{fot:array<int,float>,tax:array<int,float>,has_fot:bool,has_tax:bool}
     */
    private static function cashPayrollByPeriod(array $periods, array $useNs, array $typesOuts): array
    {
        $fot = [];
        $tax = [];
        foreach ($useNs as $n) {
            $fot[$n] = 0.0;
            $tax[$n] = 0.0;
        }
        $fotTypeIds = [];
        $taxTypeIds = [];
        foreach ($typesOuts as $tid => $td) {
            if ((int)($td['fot_kind'] ?? 0) > 0) {
                $fotTypeIds[] = (int)$tid;
            }
            if (!empty($td['is_payroll_burden'])) {
                $taxTypeIds[] = (int)$tid;
            }
        }
        if ($fotTypeIds === [] && $taxTypeIds === []) {
            return ['fot' => $fot, 'tax' => $tax, 'has_fot' => false, 'has_tax' => false];
        }
        if (!Database::tableExists('base_account_moves')) {
            return ['fot' => $fot, 'tax' => $tax, 'has_fot' => false, 'has_tax' => false];
        }

        $idx = self::periodMonthIndex($periods, $useNs);
        $mapYm = $idx['map_ym'];
        $minStart = $idx['min_start'];
        $maxEnd = $idx['max_end'];
        if ($minStart === null || $maxEnd === null || $mapYm === []) {
            return ['fot' => $fot, 'tax' => $tax, 'has_fot' => $fotTypeIds !== [], 'has_tax' => $taxTypeIds !== []];
        }

        $allIds = array_values(array_unique(array_merge($fotTypeIds, $taxTypeIds)));
        $ph = implode(',', array_fill(0, count($allIds), '?'));
        $fotSet = array_fill_keys($fotTypeIds, true);
        $taxSet = array_fill_keys($taxTypeIds, true);
        $sql = "SELECT DT, ID_TYPE, DIRECTION, SUMM
                FROM base_account_moves
                WHERE DELETED = 0 AND UNCONFIRMED = 0 AND ID_MOVEMENT_LINKED = 0
                  AND DT >= ? AND DT < ? AND ID_TYPE IN ($ph)";
        if (Database::columnExists('base_account_moves', 'IS_REFUND')) {
            $sql .= ' AND IS_REFUND = 0';
        }
        $params = array_merge([$minStart, $maxEnd], $allIds);
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $ym = date('Y-m', (int)$r['DT']);
            $n = $mapYm[$ym] ?? null;
            if ($n === null) {
                continue;
            }
            $tid = (int)$r['ID_TYPE'];
            $signed = round((int)$r['DIRECTION'] * (float)$r['SUMM'], 2);
            if (isset($fotSet[$tid])) {
                $fot[$n] = (float)($fot[$n] ?? 0.0) + $signed;
            }
            if (isset($taxSet[$tid])) {
                $tax[$n] = (float)($tax[$n] ?? 0.0) + $signed;
            }
        }

        return [
            'fot' => $fot,
            'tax' => $tax,
            'has_fot' => $fotTypeIds !== [],
            'has_tax' => $taxTypeIds !== [],
        ];
    }

    /**
     * Map each calendar month to a display period index.
     * Yearly (or multi-month) buckets expand into months so payroll still runs when year=0.
     *
     * @param array<int,array{start:int,end:int,Y?:int,m?:int}> $periods
     * @param list<int> $useNs
     * @return array{map_ym:array<string,int>,min_start:?int,max_end:?int}
     */
    private static function periodMonthIndex(array $periods, array $useNs): array
    {
        $mapYm = [];
        $minStart = null;
        $maxEnd = null;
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
            if ($minStart === null || $s < $minStart) {
                $minStart = $s;
            }
            if ($maxEnd === null || $e > $maxEnd) {
                $maxEnd = $e;
            }
            $n = (int)$n;
            if (($e - $s) > (40 * 86400)) {
                $y = (int)date('Y', $s);
                $m = (int)date('n', $s);
                for ($guard = 0; $guard < 24; $guard++) {
                    $ms = (int)(mktime(0, 0, 0, $m, 1, $y) ?: 0);
                    if ($ms < 1 || $ms >= $e) {
                        break;
                    }
                    $me = (int)(mktime(0, 0, 0, $m + 1, 1, $y) ?: 0);
                    if ($me > $s) {
                        $mapYm[sprintf('%04d-%02d', $y, $m)] = $n;
                    }
                    $m++;
                    if ($m > 12) {
                        $m = 1;
                        $y++;
                    }
                }
            } else {
                $y = (int)($p['Y'] ?? date('Y', $s));
                $m = (int)($p['m'] ?? date('n', $s));
                if ($y > 0 && $m >= 1) {
                    $mapYm[sprintf('%04d-%02d', $y, $m)] = $n;
                }
            }
        }
        return ['map_ym' => $mapYm, 'min_start' => $minStart, 'max_end' => $maxEnd];
    }
}
