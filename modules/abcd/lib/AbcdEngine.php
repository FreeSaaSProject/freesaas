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

        $services = [];
        $volumeSamples = [];
        $marginSamples = [];
        $incomplete = false;
        foreach ($rows as $r) {
            $goodId = (int)$r['good_id'];
            $revenue = (float)$r['revenue'];
            $count = (int)$r['count'];
            $matPer = AbcdCost::materialsPerDelivery($goodId, $toTs);
            $materials = round((float)$matPer['amount'] * $count, 2);
            if (!empty($matPer['incomplete'])) {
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
                'name' => (string)$r['name'],
                'count' => $count,
                'revenue' => round($revenue, 2),
                'volume_share' => $volumeShare,
                'materials' => $materials,
                'pay' => round($pay, 2),
                'contribution' => $contribution,
                'margin_pct' => $marginPct,
                'incomplete' => !empty($matPer['incomplete']),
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
            'services' => $services,
            'by_class' => $byClass,
        ];
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function service(int $goodId, string $ym): ?array
    {
        if ($goodId < 1) {
            return null;
        }
        $matrix = self::matrix($ym);
        $row = null;
        foreach ($matrix['services'] as $svc) {
            if ((int)$svc['good_id'] === $goodId) {
                $row = $svc;
                break;
            }
        }
        $name = $row['name'] ?? self::productName($goodId);
        if ($name === '' && $row === null) {
            // Still allow drill-down for a product with norms but no sales this month.
            if (!Database::tableExists('base_products')) {
                return null;
            }
            $st = Database::pdo()->prepare('SELECT id, name FROM base_products WHERE id = ? LIMIT 1');
            $st->execute([$goodId]);
            $p = $st->fetch(PDO::FETCH_ASSOC);
            if (!$p) {
                return null;
            }
            $name = (string)$p['name'];
        }
        $toTs = (int)$matrix['to_ts'];
        $fromTs = (int)$matrix['from_ts'];
        $mat = AbcdCost::materialsPerDelivery($goodId, $toTs);
        $count = (int)($row['count'] ?? 0);
        $operators = self::operatorBreakdown($goodId, $fromTs, $toTs);
        return [
            'ym' => $ym,
            'from' => $matrix['from'],
            'to' => $matrix['to'],
            'good_id' => $goodId,
            'name' => (string)$name,
            'class' => (string)($row['class'] ?? ''),
            'count' => $count,
            'revenue' => (float)($row['revenue'] ?? 0),
            'volume_share' => (float)($row['volume_share'] ?? 0),
            'materials' => (float)($row['materials'] ?? round((float)$mat['amount'] * max(1, $count), 2)),
            'materials_per_delivery' => (float)$mat['amount'],
            'pay' => (float)($row['pay'] ?? 0),
            'contribution' => (float)($row['contribution'] ?? 0),
            'margin_pct' => (float)($row['margin_pct'] ?? 0),
            'incomplete' => !empty($mat['incomplete']) || !empty($row['incomplete']),
            'norm_lines' => $mat['lines'],
            'avg_rate' => self::weightedRate($goodId, $fromTs, $toTs),
            'operators' => $operators,
            'liquidity_cutoff' => $matrix['liquidity_cutoff'],
            'margin_cutoff' => $matrix['margin_cutoff'],
            'total_revenue' => $matrix['total_revenue'],
        ];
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
