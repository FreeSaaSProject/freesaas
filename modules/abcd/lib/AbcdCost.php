<?php
declare(strict_types=1);

/**
 * Normative direct cost for a catalog service: materials (norms × unit cost) + specialist pay (rates × SUMM).
 */
final class AbcdCost
{
    /** @var array<string,array{unit_cost:float,source:string}> */
    private static array $unitCostCache = [];

    /**
     * Material lines for one service product.
     *
     * @return list<array{good_id:int,name:string,qty:float,unit_cost:float,line_cost:float,source:string}>
     */
    public static function materialLines(int $productId, ?int $asOfTs = null): array
    {
        if ($productId < 1 || !ModuleManager::isEnabled('norms') || !Database::tableExists('base_good_defaults')) {
            return [];
        }
        if (!class_exists('NormsRepository', false)) {
            require_once base_path('modules/norms/lib/NormsRepository.php');
        }
        $list = NormsRepository::list(['id_proc' => $productId, 'limit' => 500, 'offset' => 0]);
        $items = is_array($list['items'] ?? null) ? $list['items'] : [];
        if ($items === []) {
            return [];
        }
        $goodIds = [];
        foreach ($items as $row) {
            $gid = (int)($row['id_good'] ?? 0);
            if ($gid > 0) {
                $goodIds[$gid] = $gid;
            }
        }
        $names = $goodIds !== [] && class_exists('ProductsRepository', false)
            ? ProductsRepository::namesIncluding(array_values($goodIds))
            : [];
        $out = [];
        foreach ($items as $row) {
            $gid = (int)($row['id_good'] ?? 0);
            if ($gid < 1) {
                continue;
            }
            $qty = (float)($row['qtyu2'] ?? $row['qtyu'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $uc = self::unitCost($gid, $asOfTs);
            $out[] = [
                'good_id' => $gid,
                'name' => (string)($names[$gid] ?? ('#' . $gid)),
                'qty' => $qty,
                'unit_cost' => $uc['unit_cost'],
                'line_cost' => round($qty * $uc['unit_cost'], 2),
                'source' => $uc['source'],
            ];
        }
        return $out;
    }

    /** Sum of material line costs for one delivery of the service. */
    public static function materialsPerDelivery(int $productId, ?int $asOfTs = null): array
    {
        $lines = self::materialLines($productId, $asOfTs);
        $sum = 0.0;
        $incomplete = false;
        foreach ($lines as $ln) {
            $sum += (float)$ln['line_cost'];
            if (($ln['source'] ?? '') === 'none') {
                $incomplete = true;
            }
        }
        return [
            'amount' => round($sum, 2),
            'lines' => $lines,
            // Incomplete only when a norm line has no resolvable unit cost (not when norms are absent).
            'incomplete' => $incomplete,
        ];
    }

    /**
     * @return array{unit_cost:float,source:string} source: sticker|catalog|none
     */
    public static function unitCost(int $materialId, ?int $asOfTs = null): array
    {
        if ($materialId < 1) {
            return ['unit_cost' => 0.0, 'source' => 'none'];
        }
        $key = $materialId . '|' . (int)($asOfTs ?? 0);
        if (isset(self::$unitCostCache[$key])) {
            return self::$unitCostCache[$key];
        }
        $fromStickers = self::unitCostFromStickers($materialId, $asOfTs);
        if ($fromStickers !== null) {
            return self::$unitCostCache[$key] = ['unit_cost' => $fromStickers, 'source' => 'sticker'];
        }
        $catalog = self::unitCostFromCatalog($materialId);
        if ($catalog !== null) {
            return self::$unitCostCache[$key] = ['unit_cost' => $catalog, 'source' => 'catalog'];
        }
        return self::$unitCostCache[$key] = ['unit_cost' => 0.0, 'source' => 'none'];
    }

    private static function unitCostFromStickers(int $materialId, ?int $asOfTs = null): ?float
    {
        if (!ModuleManager::isEnabled('stickers') || !Database::tableExists('base_good_sticker_ins')) {
            return null;
        }
        $sql = 'SELECT AVG(CASE WHEN QTY_QTYU_RATE > 0 THEN PRICE / QTY_QTYU_RATE ELSE NULL END) AS uc
                  FROM base_good_sticker_ins
                 WHERE ID_GOOD = ? AND PRICE > 0 AND QTY_QTYU_RATE > 0';
        $params = [$materialId];
        if ($asOfTs !== null && $asOfTs > 0) {
            $sql .= ' AND DT_CREATE > 0 AND DT_CREATE <= ?';
            $params[] = $asOfTs;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $uc = $st->fetchColumn();
        if ($uc === false || $uc === null || (float)$uc <= 0) {
            return null;
        }
        return round((float)$uc, 4);
    }

    private static function unitCostFromCatalog(int $materialId): ?float
    {
        if (!Database::tableExists('base_products')) {
            return null;
        }
        $st = Database::pdo()->prepare('SELECT price FROM base_products WHERE id = ? LIMIT 1');
        $st->execute([$materialId]);
        $price = $st->fetchColumn();
        if ($price === false || $price === null || (float)$price <= 0) {
            return null;
        }
        return round((float)$price, 4);
    }

    /**
     * Specialist pay for one journal line: round(SUMM × content[TYPE]).
     * Uses the rates profile effective at $asOfTs (latest DT <= asOf).
     */
    public static function specialistPay(float $summ, int $operatorId, int $typeId, int $asOfTs): float
    {
        $rate = self::rateFraction($operatorId, $typeId, $asOfTs);
        if ($summ <= 0 || $rate <= 0) {
            return 0.0;
        }
        return (float)round($summ * $rate);
    }

    /** Commission fraction for operator × procedure type at as-of timestamp. */
    public static function rateFraction(int $operatorId, int $typeId, int $asOfTs): float
    {
        if ($operatorId < 1 || $typeId < 1) {
            return 0.0;
        }
        if (!ModuleManager::isEnabled('rates') || !class_exists('RatesRepository', false)) {
            return 0.0;
        }
        $rates = RatesRepository::latestForOperator($operatorId, $asOfTs > 0 ? $asOfTs : time());
        if ($rates === null) {
            return 0.0;
        }
        $content = is_array($rates['content'] ?? null) ? $rates['content'] : [];
        return (float)str_replace(',', '.', (string)($content[$typeId] ?? $content[(string)$typeId] ?? 0));
    }

    /**
     * One delivery economics.
     *
     * @return array{revenue:float,materials:float,pay:float,contribution:float,margin_pct:float,incomplete:bool}
     */
    public static function lineEconomics(int $productId, float $summ, int $operatorId, int $typeId, int $asOfTs): array
    {
        $mat = self::materialsPerDelivery($productId, $asOfTs);
        $materials = (float)$mat['amount'];
        $pay = self::specialistPay($summ, $operatorId, $typeId, $asOfTs);
        $contribution = round($summ - $materials - $pay, 2);
        $marginPct = $summ > 0 ? ($contribution / $summ) : 0.0;
        return [
            'revenue' => round($summ, 2),
            'materials' => $materials,
            'pay' => $pay,
            'contribution' => $contribution,
            'margin_pct' => $marginPct,
            'incomplete' => !empty($mat['incomplete']),
        ];
    }
}
