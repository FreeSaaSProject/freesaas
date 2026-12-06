<?php
declare(strict_types=1);

/**
 * Period matrix: aggregate procedures by catalog service (ID_GOOD), attach normative costs, classify A–D.
 */
final class AbcdEngine
{
    /** @var array<string,array<string,mixed>> */
    private static array $matrixCache = [];

    /**
     * @return array{
     *   ym:string,from:string,to:string,from_ts:int,to_ts:int,
     *   total_revenue:float,total_count:int,
     *   liquidity_cutoff:float,margin_cutoff:float,
     *   liquidity_threshold:string,margin_threshold:string,
     *   incomplete:bool,
     *   shared_materials_monthly:float,
     *   services:list<array<string,mixed>>,
     *   by_class:array<string,list<array<string,mixed>>>
     * }
     */
    public static function matrix(string $ym): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = date('Y-m');
        }
        if (isset(self::$matrixCache[$ym])) {
            return self::$matrixCache[$ym];
        }
        [$from, $to, $fromTs, $toTs] = self::monthBounds($ym);
        $rows = self::aggregateProcedures($fromTs, $toTs);
        $totalRevenue = 0.0;
        $totalCount = 0;
        foreach ($rows as $r) {
            $totalRevenue += (float)$r['revenue'];
            $totalCount += (int)$r['count'];
        }

        $toExclusive = $toTs + 1;
        $cogsPack = ['by_type' => [], 'by_good' => [], 'incomplete' => false, 'modes' => []];
        /** @var array<int,float> $dpsMonthlyAvg purchase DPS / 12 trailing months, by type */
        $dpsMonthlyAvg = [];
        if (class_exists('ProcedureTypeCogs', false)) {
            $cogsPack = ProcedureTypeCogs::materialsForPeriod($fromTs, $toExclusive, null);
            // DPS: smooth lump purchases — average of trailing 12 calendar months ending this month.
            $rollFromTs = self::rollingMonthsStartTs($ym, 12);
            if ($rollFromTs > 0 && $rollFromTs < $fromTs) {
                $rollPack = ProcedureTypeCogs::materialsForPeriod($rollFromTs, $toExclusive, null);
            } else {
                $rollPack = $cogsPack;
            }
            foreach ($rollPack['by_type'] as $tid => $amt) {
                $dpsMonthlyAvg[(int)$tid] = round((float)$amt / 12.0, 4);
            }
            if (!empty($rollPack['incomplete'])) {
                $cogsPack['incomplete'] = true;
            }
        }

        // Revenue by procedure_type — used to split DPS materials tagged to a type across its services.
        $revByType = [];
        foreach ($rows as $r) {
            $tid = class_exists('ProcedureTypeCogs', false)
                ? ProcedureTypeCogs::typeIdForProduct((int)$r['good_id'])
                : 0;
            $revByType[$tid] = (float)($revByType[$tid] ?? 0) + (float)$r['revenue'];
        }
        // Untagged purchase DPS (type 0): clinic overhead — do NOT push into per-service ABCD rows.
        // Revenue-share allocation of shared stays on /finance/directions.
        $sharedMaterialsMonthly = round((float)($dpsMonthlyAvg[0] ?? 0), 2);

        $services = [];
        $volumeSamples = [];
        $marginSamples = [];
        $incomplete = !empty($cogsPack['incomplete']);
        foreach ($rows as $r) {
            $goodId = (int)$r['good_id'];
            $revenue = (float)$r['revenue'];
            $count = (int)$r['count'];
            $typeId = class_exists('ProcedureTypeCogs', false)
                ? ProcedureTypeCogs::typeIdForProduct($goodId)
                : 0;
            $mode = class_exists('ProcedureTypeCogs', false)
                ? ProcedureTypeCogs::effectiveMode($typeId)
                : 'norms';
            $matIncomplete = false;
            if ($mode === 'actual') {
                $materials = round((float)($cogsPack['by_good'][$goodId] ?? 0), 2);
                $matPerAmount = $count > 0 ? round($materials / $count, 4) : 0.0;
            } elseif ($mode === 'dps') {
                // Trailing-12m avg of purchases tagged to this procedure_type, split by this month's type revenue.
                $typePool = $typeId > 0 ? (float)($dpsMonthlyAvg[$typeId] ?? 0) : 0.0;
                $typeRev = (float)($revByType[$typeId] ?? 0);
                $materials = ($typePool != 0.0 && $typeRev > 0.0)
                    ? round($typePool * ($revenue / $typeRev), 2)
                    : 0.0;
                $matPerAmount = $count > 0 ? round($materials / $count, 4) : 0.0;
            } else {
                $matPer = AbcdCost::materialsPerDelivery($goodId, $toTs);
                $materials = round((float)$matPer['amount'] * $count, 2);
                $matIncomplete = !empty($matPer['incomplete']);
                $matPerAmount = (float)$matPer['amount'];
            }
            if ($matIncomplete) {
                $incomplete = true;
            }
            $pay = self::payForService($goodId, $fromTs, $toTs);
            $contribution = round($revenue - $materials - $pay, 2);
            $marginPct = $revenue > 0 ? ($contribution / $revenue) : 0.0;
            $volumeShare = $totalRevenue > 0 ? ($revenue / $totalRevenue) : 0.0;
            $volumeSamples[] = $volumeShare;
            $marginSamples[] = $marginPct;
            $services[] = [
                'good_id' => $goodId,
                'type_id' => $typeId,
                'cogs_mode' => $mode,
                'name' => (string)$r['name'],
                'count' => $count,
                'revenue' => round($revenue, 2),
                'volume_share' => $volumeShare,
                'materials' => $materials,
                'materials_per_delivery' => $matPerAmount,
                'pay' => round($pay, 2),
                'contribution' => $contribution,
                'margin_pct' => $marginPct,
                'incomplete' => $matIncomplete,
                'class' => '',
            ];
        }

        $cfg = AbcdConfig::formValues();
        $liqCutoff = AbcdConfig::resolveCutoff($cfg['liquidity_threshold'], $volumeSamples);
        $marCutoff = AbcdConfig::resolveCutoff($cfg['margin_threshold'], $marginSamples);

        $byClass = ['A' => [], 'B' => [], 'C' => [], 'D' => []];
        foreach ($services as &$svc) {
            $cls = AbcdClassifier::classify(
                (float)$svc['volume_share'],
                (float)$svc['margin_pct'],
                $liqCutoff,
                $marCutoff
            );
            $svc['class'] = $cls;
            $byClass[$cls][] = $svc;
        }
        unset($svc);

        usort($services, static function (array $a, array $b): int {
            $c = strcmp((string)$a['class'], (string)$b['class']);
            if ($c !== 0) {
                return $c;
            }
            return (float)$b['revenue'] <=> (float)$a['revenue'];
        });

        return self::$matrixCache[$ym] = [
            'ym' => $ym,
            'from' => $from,
            'to' => $to,
            'from_ts' => $fromTs,
            'to_ts' => $toTs,
            'total_revenue' => round($totalRevenue, 2),
            'total_count' => $totalCount,
            'liquidity_cutoff' => $liqCutoff,
            'margin_cutoff' => $marCutoff,
            'liquidity_threshold' => $cfg['liquidity_threshold'],
            'margin_threshold' => $cfg['margin_threshold'],
            'incomplete' => $incomplete,
            'shared_materials_monthly' => $sharedMaterialsMonthly,
            'services' => $services,
            'by_class' => $byClass,
        ];
    }

    /**
     * Drill for one catalog service. With no sales in $ym, returns an estimate from list price + norms/rates.
     *
     * @param array{mat_alloc?:string,fee_id?:int|null,rate_mode?:string} $opts
     * @return array<string,mixed>|null
     */
    public static function service(int $goodId, string $ym, array $opts = []): ?array
    {
        if ($goodId < 1) {
            return null;
        }
        if (!class_exists('AbcdServiceCalc', false)) {
            require_once __DIR__ . '/AbcdServiceCalc.php';
        }
        $opts = AbcdServiceCalc::normalizeOpts($opts);

        $matrix = self::matrix($ym);
        $row = null;
        foreach ($matrix['services'] as $svc) {
            if ((int)$svc['good_id'] === $goodId) {
                $row = $svc;
                break;
            }
        }

        $product = self::productRow($goodId);
        if ($product === null && $row === null) {
            return null;
        }
        $name = (string)($row['name'] ?? ($product['name'] ?? self::productName($goodId)));
        if ($name === '') {
            return null;
        }
        if ($product !== null && !empty($product['is_material']) && $row === null) {
            return null;
        }

        $toTs = (int)$matrix['to_ts'];
        $fromTs = (int)$matrix['from_ts'];
        $count = (int)($row['count'] ?? 0);
        $typeId = (int)($row['type_id'] ?? ($product['type_id'] ?? 0));
        if ($typeId < 1 && class_exists('ProcedureTypeCogs', false)) {
            $typeId = ProcedureTypeCogs::typeIdForProduct($goodId);
        }
        $mode = (string)($row['cogs_mode'] ?? (
            class_exists('ProcedureTypeCogs', false)
                ? ProcedureTypeCogs::effectiveMode($typeId)
                : 'norms'
        ));

        $estimate = $count < 1;
        $listPrice = (float)($product['price'] ?? 0);
        $periodRev = (float)($row['revenue'] ?? 0);
        $periodMat = (float)($row['materials'] ?? 0);
        $periodPay = (float)($row['pay'] ?? 0);
        $periodContrib = (float)($row['contribution'] ?? 0);
        $periodMargin = (float)($row['margin_pct'] ?? 0);

        $mat = ['amount' => 0.0, 'lines' => [], 'incomplete' => false];
        $materialsNote = '';
        if ($mode === 'norms') {
            $mat = AbcdCost::materialsPerDelivery($goodId, $toTs);
        } elseif ($estimate && $mode === 'dps') {
            $materialsNote = 'dps_no_fact';
        } elseif ($estimate && $mode === 'actual') {
            $materialsNote = 'actual_no_fact';
        }

        $unitRev = $estimate
            ? $listPrice
            : ($count > 0 ? round($periodRev / $count, 4) : 0.0);
        $unitMatTagged = $estimate
            ? (float)$mat['amount']
            : (float)($row['materials_per_delivery'] ?? $mat['amount']);

        $sharedPack = AbcdServiceCalc::sharedPool(
            (string)$opts['mat_alloc'],
            $ym,
            $fromTs,
            $toTs
        );
        $unitMatShared = AbcdServiceCalc::sharedPerDelivery(
            (float)$sharedPack['pool'],
            (float)$sharedPack['clinic_rev'],
            $unitRev
        );

        $eligible = AbcdServiceCalc::eligibleRates($typeId, $goodId, $toTs);
        $ratePack = AbcdServiceCalc::resolveRate((string)$opts['rate_mode'], $eligible, $unitRev);
        // Fact month: default unit pay follows rate_mode what-if (plan); period KPI stay factual.
        $unitPay = (float)$ratePack['pay'];
        $unitRate = (float)$ratePack['rate'];

        $feePct = AbcdServiceCalc::feePercent((int)$opts['fee_id']);
        $unitFee = $unitRev > 0 && $feePct > 0
            ? round($unitRev * $feePct / 100.0, 2)
            : 0.0;

        $unitContrib = round($unitRev - $unitMatTagged - $unitMatShared - $unitPay - $unitFee, 2);
        $unitMargin = $unitRev > 0 ? ($unitContrib / $unitRev) : 0.0;

        $incomplete = !empty($mat['incomplete'])
            || !empty($row['incomplete'])
            || ($estimate && $listPrice <= 0)
            || !empty($ratePack['incomplete']);

        $operators = $estimate ? [] : self::operatorBreakdown($goodId, $fromTs, $toTs);

        return [
            'ym' => $ym,
            'from' => $matrix['from'],
            'to' => $matrix['to'],
            'good_id' => $goodId,
            'type_id' => $typeId,
            'cogs_mode' => $mode,
            'name' => $name,
            'class' => (string)($row['class'] ?? ''),
            'count' => $count,
            'revenue' => $periodRev,
            'volume_share' => (float)($row['volume_share'] ?? 0),
            'materials' => $periodMat,
            'materials_per_delivery' => $unitMatTagged,
            'pay' => $periodPay,
            'contribution' => $periodContrib,
            'margin_pct' => $estimate ? $unitMargin : $periodMargin,
            'incomplete' => $incomplete,
            'estimate' => $estimate,
            'list_price' => $listPrice,
            'unit_revenue' => $unitRev,
            'unit_materials' => $unitMatTagged,
            'unit_materials_shared' => $unitMatShared,
            'unit_pay' => $unitPay,
            'unit_fee' => $unitFee,
            'unit_fee_pct' => $feePct,
            'unit_contribution' => $unitContrib,
            'norm_lines' => $mode === 'norms' ? $mat['lines'] : [],
            'avg_rate' => $unitRate,
            'operators' => $operators,
            'materials_note' => $materialsNote,
            'shared_materials_monthly' => (float)($matrix['shared_materials_monthly'] ?? 0),
            'shared_pool' => (float)$sharedPack['pool'],
            'shared_clinic_rev' => (float)$sharedPack['clinic_rev'],
            'mat_alloc' => (string)$opts['mat_alloc'],
            'fee_id' => (int)$opts['fee_id'],
            'fee_agreements' => AbcdServiceCalc::feeAgreements(),
            'rate_mode' => (string)$opts['rate_mode'],
            'rate_eligible' => $eligible,
            'liquidity_cutoff' => $matrix['liquidity_cutoff'],
            'margin_cutoff' => $matrix['margin_cutoff'],
            'total_revenue' => $matrix['total_revenue'],
        ];
    }

    /** @return array<string,mixed>|null */
    private static function productRow(int $goodId): ?array
    {
        if ($goodId < 1 || !Database::tableExists('base_products')) {
            return null;
        }
        if (class_exists('ProductsRepository', false)) {
            $p = ProductsRepository::find($goodId);
            return is_array($p) ? $p : null;
        }
        $st = Database::pdo()->prepare(
            'SELECT id, name, price, enabled, is_material, type_id FROM base_products WHERE id = ? LIMIT 1'
        );
        $st->execute([$goodId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Year rollup by procedure_type for reconcile with /finance/directions.
     *
     * @return list<array{id:int,name:string,revenue:float,materials:float,pay:float,contribution:float,cogs_mode:string}>
     */
    public static function typeRollup(int $year, ?int $toMonth = null): array
    {
        if ($year < 2000 || $year > 2100) {
            $year = (int)date('Y');
        }
        $toMonth = $toMonth !== null ? max(1, min(12, $toMonth)) : 12;
        if ($year === (int)date('Y')) {
            $toMonth = min($toMonth, (int)date('n'));
        }
        $byType = [];
        $names = class_exists('ProcedureTypesRepository', false)
            ? ProcedureTypesRepository::names()
            : [];
        for ($m = 1; $m <= $toMonth; $m++) {
            $ym = sprintf('%04d-%02d', $year, $m);
            $matrix = self::matrix($ym);
            foreach ($matrix['services'] as $svc) {
                $tid = (int)($svc['type_id'] ?? 0);
                if (!isset($byType[$tid])) {
                    $byType[$tid] = [
                        'id' => $tid,
                        'name' => $tid > 0
                            ? (string)($names[$tid] ?? ('#' . $tid))
                            : t('abcd.reconcile.shared'),
                        'revenue' => 0.0,
                        'materials' => 0.0,
                        'pay' => 0.0,
                        'contribution' => 0.0,
                        'cogs_mode' => (string)($svc['cogs_mode'] ?? ''),
                    ];
                }
                $byType[$tid]['revenue'] += (float)$svc['revenue'];
                $byType[$tid]['materials'] += (float)$svc['materials'];
                $byType[$tid]['pay'] += (float)$svc['pay'];
                $byType[$tid]['contribution'] += (float)$svc['contribution'];
                if (($svc['cogs_mode'] ?? '') !== '') {
                    $byType[$tid]['cogs_mode'] = (string)$svc['cogs_mode'];
                }
            }
            // Year rollup does not need month matrices after fold — free peak RAM before finance.
            unset(self::$matrixCache[$ym]);
        }
        foreach ($byType as $tid => $row) {
            $byType[$tid]['revenue'] = round((float)$row['revenue'], 2);
            $byType[$tid]['materials'] = round((float)$row['materials'], 2);
            $byType[$tid]['pay'] = round((float)$row['pay'], 2);
            $byType[$tid]['contribution'] = round((float)$row['contribution'], 2);
        }
        $list = array_values($byType);
        usort($list, static function (array $a, array $b): int {
            return (float)$b['contribution'] <=> (float)$a['contribution'];
        });
        return $list;
    }

    /**
     * Snapshot for one procedure journal row (edit / list hooks).
     *
     * @param array<string,mixed> $proc
     * @return array<string,mixed>
     */
    public static function forProcedure(array $proc, ?string $ym = null): array
    {
        $goodId = (int)($proc['id_good'] ?? $proc['ID_GOOD'] ?? 0);
        $summ = (float)str_replace(',', '.', (string)($proc['summ'] ?? $proc['SUMM'] ?? 0));
        $operatorId = (int)($proc['id_operator'] ?? $proc['ID_OPERATOR'] ?? 0);
        $typeId = (int)($proc['type'] ?? $proc['TYPE'] ?? 0);
        $dt = (int)($proc['dtstart'] ?? $proc['DTSTART'] ?? time());
        $ym = $ym !== null && preg_match('/^\d{4}-\d{2}$/', $ym)
            ? $ym
            : date('Y-m', $dt > 0 ? $dt : time());

        $eco = AbcdCost::lineEconomics($goodId, $summ, $operatorId, $typeId, $dt);
        $class = '';
        if ($goodId > 0) {
            $matrix = self::matrix($ym);
            foreach ($matrix['services'] as $svc) {
                if ((int)$svc['good_id'] === $goodId) {
                    $class = (string)$svc['class'];
                    break;
                }
            }
            if ($class === '' && $eco['revenue'] > 0) {
                $class = AbcdClassifier::classify(
                    0.0,
                    (float)$eco['margin_pct'],
                    (float)$matrix['liquidity_cutoff'],
                    (float)$matrix['margin_cutoff']
                );
            }
        }
        return [
            'ym' => $ym,
            'good_id' => $goodId,
            'class' => $class,
            'revenue' => $eco['revenue'],
            'materials' => $eco['materials'],
            'pay' => $eco['pay'],
            'contribution' => $eco['contribution'],
            'margin_pct' => $eco['margin_pct'],
            'incomplete' => $eco['incomplete'],
        ];
    }

    /**
     * @return array{0:string,1:string,2:int,3:int}
     */
    public static function monthBounds(string $ym): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = date('Y-m');
        }
        $from = $ym . '-01';
        $to = date('Y-m-t', (int)strtotime($from . ' 12:00:00'));
        $fromTs = (int)strtotime($from . ' 00:00:00');
        $toTs = (int)strtotime($to . ' 23:59:59');
        return [$from, $to, $fromTs, $toTs];
    }

    /** Start timestamp of the first month in a trailing window of $months ending at $ym (inclusive). */
    public static function rollingMonthsStartTs(string $ym, int $months = 12): int
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym) || $months < 1) {
            return 0;
        }
        $y = (int)substr($ym, 0, 4);
        $m = (int)substr($ym, 5, 2);
        $back = $months - 1;
        $m -= $back;
        while ($m < 1) {
            $m += 12;
            $y--;
        }
        return (int)(mktime(0, 0, 0, $m, 1, $y) ?: 0);
    }

    /**
     * @return list<array{good_id:int,name:string,count:int,revenue:float}>
     */
    private static function aggregateProcedures(int $fromTs, int $toTs): array
    {
        if (!Database::tableExists('base_procedures') || $fromTs >= $toTs) {
            return [];
        }
        $sql = 'SELECT p.ID_GOOD AS good_id,
                       COALESCE(NULLIF(g.name, \'\'), CONCAT(\'#\', p.ID_GOOD)) AS name,
                       COUNT(*) AS cnt,
                       COALESCE(SUM(p.SUMM), 0) AS revenue
                  FROM base_procedures p
             LEFT JOIN base_products g ON g.id = p.ID_GOOD
                 WHERE p.ENABLED > 0 AND p.SUMM > 0 AND p.ID_GOOD > 0
                   AND p.DTSTART >= ? AND p.DTSTART <= ?
              GROUP BY p.ID_GOOD, g.name
              ORDER BY revenue DESC';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$fromTs, $toTs]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[] = [
                'good_id' => (int)$r['good_id'],
                'name' => (string)$r['name'],
                'count' => (int)$r['cnt'],
                'revenue' => (float)$r['revenue'],
            ];
        }
        return $out;
    }

    private static function payForService(int $goodId, int $fromTs, int $toTs): float
    {
        if ($goodId < 1 || !Database::tableExists('base_procedures')) {
            return 0.0;
        }
        if (!ModuleManager::isEnabled('rates') || !class_exists('RatesRepository', false)) {
            return 0.0;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID_OPERATOR AS operator_id, TYPE AS type_id, SUMM AS summ, DTSTART AS dtstart
               FROM base_procedures
              WHERE ENABLED > 0 AND SUMM > 0 AND ID_GOOD = ?
                AND DTSTART >= ? AND DTSTART <= ?'
        );
        $st->execute([$goodId, $fromTs, $toTs]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return 0.0;
        }
        $ops = [];
        foreach ($rows as $r) {
            $oid = (int)$r['operator_id'];
            if ($oid > 0) {
                $ops[$oid] = $oid;
            }
        }
        $pay = 0.0;
        foreach ($rows as $r) {
            // Per-row as-of = procedure start → September uses base rates, October uses boost.
            $pay += AbcdCost::specialistPay(
                (float)$r['summ'],
                (int)$r['operator_id'],
                (int)$r['type_id'],
                (int)$r['dtstart']
            );
        }
        return round($pay, 2);
    }

    /**
     * Specialists who delivered the service in the period, with the rate fraction used on their lines.
     *
     * @return list<array{user_id:int,name:string,count:int,revenue:float,pay:float,rate:float,rate_pct:float}>
     */
    private static function operatorBreakdown(int $goodId, int $fromTs, int $toTs): array
    {
        if ($goodId < 1 || !Database::tableExists('base_procedures')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID_OPERATOR AS operator_id, TYPE AS type_id, SUMM AS summ, DTSTART AS dtstart
               FROM base_procedures
              WHERE ENABLED > 0 AND SUMM > 0 AND ID_GOOD = ?
                AND DTSTART >= ? AND DTSTART <= ?'
        );
        $st->execute([$goodId, $fromTs, $toTs]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        /** @var array<int,array{user_id:int,count:int,revenue:float,pay:float,rate_w:float}> $agg */
        $agg = [];
        foreach ($rows as $r) {
            $oid = (int)$r['operator_id'];
            if ($oid < 1) {
                continue;
            }
            $summ = (float)$r['summ'];
            $rate = AbcdCost::rateFraction($oid, (int)$r['type_id'], (int)$r['dtstart']);
            $pay = $rate > 0 ? (float)round($summ * $rate) : 0.0;
            if (!isset($agg[$oid])) {
                $agg[$oid] = ['user_id' => $oid, 'count' => 0, 'revenue' => 0.0, 'pay' => 0.0, 'rate_w' => 0.0];
            }
            $agg[$oid]['count']++;
            $agg[$oid]['revenue'] += $summ;
            $agg[$oid]['pay'] += $pay;
            $agg[$oid]['rate_w'] += $summ * $rate;
        }
        $names = $agg !== [] && class_exists('UsersRepository', false)
            ? UsersRepository::staffNamesIncluding(array_keys($agg))
            : [];
        $out = [];
        foreach ($agg as $oid => $a) {
            $rev = (float)$a['revenue'];
            $out[] = [
                'user_id' => $oid,
                'name' => (string)($names[$oid] ?? ('#' . $oid)),
                'count' => (int)$a['count'],
                'revenue' => round($rev, 2),
                'pay' => round((float)$a['pay'], 2),
                'rate' => $rev > 0 ? ((float)$a['rate_w'] / $rev) : 0.0,
                'rate_pct' => $rev > 0 ? round(100.0 * ((float)$a['rate_w'] / $rev), 1) : 0.0,
            ];
        }
        usort($out, static fn(array $a, array $b): int => (float)$b['revenue'] <=> (float)$a['revenue']);
        return $out;
    }

    private static function weightedRate(int $goodId, int $fromTs, int $toTs): float
    {
        if ($goodId < 1 || !Database::tableExists('base_procedures') || !ModuleManager::isEnabled('rates')) {
            return 0.0;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID_OPERATOR AS operator_id, TYPE AS type_id, SUMM AS summ, DTSTART AS dtstart
               FROM base_procedures
              WHERE ENABLED > 0 AND SUMM > 0 AND ID_GOOD = ?
                AND DTSTART >= ? AND DTSTART <= ?'
        );
        $st->execute([$goodId, $fromTs, $toTs]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $wSumm = 0.0;
        $wPay = 0.0;
        foreach ($rows as $r) {
            $summ = (float)$r['summ'];
            if ($summ <= 0) {
                continue;
            }
            $pay = AbcdCost::specialistPay($summ, (int)$r['operator_id'], (int)$r['type_id'], (int)$r['dtstart']);
            $wSumm += $summ;
            $wPay += $pay;
        }
        return $wSumm > 0 ? ($wPay / $wSumm) : 0.0;
    }

    private static function productName(int $goodId): string
    {
        if ($goodId < 1 || !Database::tableExists('base_products')) {
            return '';
        }
        $st = Database::pdo()->prepare('SELECT name FROM base_products WHERE id = ? LIMIT 1');
        $st->execute([$goodId]);
        return (string)($st->fetchColumn() ?: '');
    }
}
