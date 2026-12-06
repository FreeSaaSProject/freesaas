<?php
declare(strict_types=1);

/**
 * What-if / unit economics for /abcd/services/{id}: shared DPS alloc, remittance fee, eligible rates.
 */
final class AbcdServiceCalc
{
    public const MAT_ROLL12 = 'roll12';
    public const MAT_LAST30 = 'last30';
    public const MAT_OFF = 'off';

    /**
     * @param array{mat_alloc?:string,fee_id?:int|null,rate_mode?:string} $raw
     * @return array{mat_alloc:string,fee_id:int,rate_mode:string}
     */
    public static function normalizeOpts(array $raw): array
    {
        $mat = strtolower(trim((string)($raw['mat_alloc'] ?? self::MAT_ROLL12)));
        if (!in_array($mat, [self::MAT_ROLL12, self::MAT_LAST30, self::MAT_OFF], true)) {
            $mat = self::MAT_ROLL12;
        }
        $feeId = array_key_exists('fee_id', $raw) ? (int)$raw['fee_id'] : self::defaultFeeId();
        if ($feeId < 0) {
            $feeId = 0;
        }
        $rateMode = trim((string)($raw['rate_mode'] ?? 'avg'));
        if ($rateMode !== 'avg' && !preg_match('/^op:(\d+)$/', $rateMode)) {
            $rateMode = 'avg';
        }
        return [
            'mat_alloc' => $mat,
            'fee_id' => $feeId,
            'rate_mode' => $rateMode,
        ];
    }

    public static function defaultFeeId(): int
    {
        $list = self::feeAgreements();
        return $list !== [] ? (int)$list[0]['id'] : 0;
    }

    /**
     * @return list<array{id:int,name:string,fee_percent:float}>
     */
    public static function feeAgreements(): array
    {
        if (!ModuleManager::isEnabled('remittances')) {
            return [];
        }
        if (!class_exists('RemittanceAgreementsRepository', false)) {
            $path = base_path('modules/remittances/lib/RemittanceAgreementsRepository.php');
            if (is_file($path)) {
                require_once $path;
            }
        }
        if (!class_exists('RemittanceAgreementsRepository', false)
            || !RemittanceAgreementsRepository::tableReady()
        ) {
            return [];
        }
        $out = [];
        foreach (RemittanceAgreementsRepository::listEnabled() as $row) {
            $out[] = [
                'id' => (int)($row['id'] ?? 0),
                'name' => (string)($row['name'] ?? ''),
                'fee_percent' => (float)($row['fee_percent'] ?? 0),
            ];
        }
        return $out;
    }

    public static function feePercent(int $feeId): float
    {
        if ($feeId < 1) {
            return 0.0;
        }
        foreach (self::feeAgreements() as $a) {
            if ((int)$a['id'] === $feeId) {
                return (float)$a['fee_percent'];
            }
        }
        return 0.0;
    }

    /**
     * Shared (untagged) purchase pool for allocation window, and clinic revenue in that window.
     *
     * @return array{pool:float,clinic_rev:float,from_ts:int,to_ts:int,label:string}
     */
    public static function sharedPool(string $matAlloc, string $ym, int $monthFromTs, int $monthToTs): array
    {
        if ($matAlloc === self::MAT_OFF || !class_exists('ProcedureTypeCogs', false)) {
            return ['pool' => 0.0, 'clinic_rev' => 0.0, 'from_ts' => 0, 'to_ts' => 0, 'label' => $matAlloc];
        }
        $toExclusive = $monthToTs + 1;
        if ($matAlloc === self::MAT_LAST30) {
            $fromTs = max(0, $monthToTs - (30 * 86400) + 1);
            $pack = ProcedureTypeCogs::materialsForPeriod($fromTs, $toExclusive, null);
            $pool = round((float)($pack['by_type'][0] ?? 0), 2);
            $clinicRev = self::clinicRevenue($fromTs, $monthToTs);
            return [
                'pool' => $pool,
                'clinic_rev' => $clinicRev,
                'from_ts' => $fromTs,
                'to_ts' => $monthToTs,
                'label' => self::MAT_LAST30,
            ];
        }
        // roll12: one month of trailing-12m average untagged purchases
        $rollFrom = AbcdEngine::rollingMonthsStartTs($ym, 12);
        if ($rollFrom < 1) {
            $rollFrom = $monthFromTs;
        }
        $pack = ProcedureTypeCogs::materialsForPeriod($rollFrom, $toExclusive, null);
        $pool = round((float)($pack['by_type'][0] ?? 0) / 12.0, 2);
        // Share against this month's clinic revenue (same axis as service month).
        $clinicRev = self::clinicRevenue($monthFromTs, $monthToTs);
        return [
            'pool' => $pool,
            'clinic_rev' => $clinicRev,
            'from_ts' => $rollFrom,
            'to_ts' => $monthToTs,
            'label' => self::MAT_ROLL12,
        ];
    }

    /**
     * Unit share of shared pool for one delivery weight $unitRev.
     * Fact: unitRev = period service rev / count. Estimate: list price.
     */
    public static function sharedPerDelivery(float $pool, float $clinicRev, float $unitRev): float
    {
        if ($pool <= 0.0 || $unitRev <= 0.0) {
            return 0.0;
        }
        if ($clinicRev > 0.0) {
            return round($pool * ($unitRev / $clinicRev), 2);
        }
        // No clinic revenue in window — treat as sole sale.
        return round($pool, 2);
    }

    public static function clinicRevenue(int $fromTs, int $toTs): float
    {
        if ($fromTs > $toTs || !Database::tableExists('base_procedures')) {
            return 0.0;
        }
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(SUMM), 0) FROM base_procedures
              WHERE ENABLED > 0 AND SUMM > 0 AND ID_GOOD > 0
                AND DTSTART >= ? AND DTSTART <= ?'
        );
        $st->execute([$fromTs, $toTs]);
        return round((float)$st->fetchColumn(), 2);
    }

    /**
     * Eligible specialist rates for type+product as-of $asOfTs.
     *
     * @return list<array{user_id:int,name:string,rate:float}>
     */
    public static function eligibleRates(int $typeId, int $productId, int $asOfTs): array
    {
        if ($typeId < 1 || !ModuleManager::isEnabled('rates') || !class_exists('RatesRepository', false)) {
            return [];
        }
        $list = RatesRepository::list([
            'limit' => 200,
            'offset' => 0,
            'order' => 'h.DT DESC',
        ]);
        $items = is_array($list['items'] ?? null) ? $list['items'] : [];
        $ops = [];
        foreach ($items as $row) {
            $oid = (int)($row['operator_id'] ?? 0);
            if ($oid > 0) {
                $ops[$oid] = $oid;
            }
        }
        if ($ops === []) {
            return [];
        }
        $out = [];
        $names = class_exists('UsersRepository', false)
            ? UsersRepository::staffNamesIncluding(array_values($ops))
            : [];
        foreach ($ops as $oid) {
            $prof = RatesRepository::latestForOperator($oid, $asOfTs > 0 ? $asOfTs : time());
            if ($prof === null) {
                continue;
            }
            if (!self::profileEligible($prof, $typeId, $productId)) {
                continue;
            }
            $content = is_array($prof['content'] ?? null) ? $prof['content'] : [];
            $rate = (float)str_replace(',', '.', (string)($content[$typeId] ?? $content[(string)$typeId] ?? 0));
            if ($rate <= 0.0 || $rate > 1.0) {
                continue;
            }
            $out[] = [
                'user_id' => $oid,
                'name' => (string)($names[$oid] ?? ('#' . $oid)),
                'rate' => round($rate, 6),
            ];
        }
        usort($out, static function (array $a, array $b): int {
            return $a['name'] <=> $b['name'];
        });
        return $out;
    }

    /**
     * @param array<string,mixed> $prof
     */
    public static function profileEligible(array $prof, int $typeId, int $productId): bool
    {
        $banBooking = is_array($prof['ban_booking'] ?? null) ? $prof['ban_booking'] : [];
        $banOnline = is_array($prof['ban_online'] ?? null) ? $prof['ban_online'] : [];
        $banProcs = is_array($prof['ban_procs'] ?? null) ? $prof['ban_procs'] : [];
        if (!empty($banBooking[$typeId]) || !empty($banBooking[(string)$typeId])) {
            return false;
        }
        if (!empty($banOnline[$typeId]) || !empty($banOnline[(string)$typeId])) {
            return false;
        }
        if ($productId > 0 && (!empty($banProcs[$productId]) || !empty($banProcs[(string)$productId]))) {
            return false;
        }
        return true;
    }

    /**
     * @param list<array{user_id:int,name:string,rate:float}> $eligible
     * @return array{rate:float,pay:float,incomplete:bool,user_id:int}
     */
    public static function resolveRate(string $rateMode, array $eligible, float $unitRev): array
    {
        if ($eligible === [] || $unitRev <= 0) {
            return ['rate' => 0.0, 'pay' => 0.0, 'incomplete' => true, 'user_id' => 0];
        }
        if (preg_match('/^op:(\d+)$/', $rateMode, $m)) {
            $oid = (int)$m[1];
            foreach ($eligible as $e) {
                if ((int)$e['user_id'] === $oid) {
                    $rate = (float)$e['rate'];
                    return [
                        'rate' => $rate,
                        'pay' => (float)round($unitRev * $rate),
                        'incomplete' => false,
                        'user_id' => $oid,
                    ];
                }
            }
            // Fallback to avg if op not eligible.
        }
        $sum = 0.0;
        foreach ($eligible as $e) {
            $sum += (float)$e['rate'];
        }
        $rate = round($sum / count($eligible), 6);
        return [
            'rate' => $rate,
            'pay' => (float)round($unitRev * $rate),
            'incomplete' => false,
            'user_id' => 0,
        ];
    }
}
