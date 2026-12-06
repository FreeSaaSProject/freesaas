<?php
declare(strict_types=1);

/**
 * Per-procedure-type materials COGS for finance directions + abcd.
 * Modes: norms | actual (sticker outs) | dps (purchase move types by ID_PROCEDURE_TYPE).
 * Purchase DPS stay out of direct DPS costs; they only feed the materials column in dps mode.
 */
final class ProcedureTypeCogs
{
    public const MODE_NORMS = 'norms';
    public const MODE_ACTUAL = 'actual';
    public const MODE_DPS = 'dps';

    /** @var array<int,string>|null */
    private static ?array $modeMapCache = null;

    /** @var array<int,bool>|null */
    private static ?array $purchaseTypeIds = null;

    public static function resetCache(): void
    {
        self::$modeMapCache = null;
        self::$purchaseTypeIds = null;
    }

    /**
     * Stored mode per type id (before soft degradation).
     *
     * @return array<int,string> typeId => norms|actual
     */
    public static function modeMap(): array
    {
        if (self::$modeMapCache !== null) {
            return self::$modeMapCache;
        }
        $out = [];
        if (!Database::tableExists('base_procedure_types')) {
            return self::$modeMapCache = $out;
        }
        $cogsCol = Database::columnExists('base_procedure_types', 'COGS_MODE');
        $sql = $cogsCol
            ? 'SELECT ID, COGS_MODE AS cogs_mode FROM base_procedure_types'
            : 'SELECT ID, 1 AS cogs_mode FROM base_procedure_types';
        $st = Database::pdo()->query($sql);
        $rows = $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        foreach ($rows as $r) {
            $id = (int)($r['ID'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $raw = class_exists('ProcedureTypesRepository', false)
                ? ProcedureTypesRepository::normalizeCogsMode($r['cogs_mode'] ?? 1)
                : (int)($r['cogs_mode'] ?? 1);
            if ($raw === ProcedureTypesRepository::COGS_ACTUAL) {
                $out[$id] = self::MODE_ACTUAL;
            } elseif ($raw === ProcedureTypesRepository::COGS_DPS) {
                $out[$id] = self::MODE_DPS;
            } else {
                $out[$id] = self::MODE_NORMS;
            }
        }
        return self::$modeMapCache = $out;
    }

    /** True when at least one consumption norm row exists. */
    public static function hasAnyNorms(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        if (!Database::tableExists('base_good_defaults')) {
            return $cached = false;
        }
        $n = Database::pdo()->query('SELECT 1 FROM base_good_defaults LIMIT 1');
        return $cached = ($n !== false && $n->fetchColumn() !== false);
    }

    /** Effective mode after soft module/data checks. */
    public static function effectiveMode(int $typeId): string
    {
        $map = self::modeMap();
        $stored = $map[$typeId] ?? self::MODE_NORMS;
        if ($stored === self::MODE_NORMS) {
            if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('norms')) {
                return self::MODE_DPS;
            }
            if (!Database::tableExists('base_good_defaults') || !self::hasAnyNorms()) {
                // Empty norms → purchase DPS by direction tag (interim; better than unlinked writeoffs).
                return self::MODE_DPS;
            }
        }
        return $stored;
    }

    /**
     * Positive materials cost by procedure_type for [fromTs, toTs].
     * Free writeoffs (no ID_PROC) go to type 0 (shared).
     *
     * @return array{by_type:array<int,float>,by_good:array<int,float>,incomplete:bool,modes:array<int,string>}
     */
    public static function materialsForPeriod(int $fromTs, int $toTs, ?int $branchId = null): array
    {
        $byType = [];
        $byGood = [];
        $incomplete = false;
        $modes = [];
        if ($fromTs < 1 || $toTs <= $fromTs) {
            return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => false, 'modes' => $modes];
        }

        $map = self::modeMap();
        $typeIds = array_keys($map);

        $normsTypes = [];
        $actualTypes = [];
        $dpsTypes = [];
        foreach ($typeIds as $tid) {
            $eff = self::effectiveMode((int)$tid);
            $modes[(int)$tid] = $eff;
            if ($eff === self::MODE_NORMS) {
                $normsTypes[(int)$tid] = true;
            } elseif ($eff === self::MODE_DPS) {
                $dpsTypes[(int)$tid] = true;
            } else {
                $actualTypes[(int)$tid] = true;
            }
        }
        $modes[0] = $dpsTypes !== [] ? self::MODE_DPS : self::MODE_ACTUAL;

        if ($normsTypes !== []) {
            $pack = self::normsMaterials($fromTs, $toTs, $branchId, $normsTypes);
            foreach ($pack['by_type'] as $tid => $amt) {
                $byType[(int)$tid] = round((float)($byType[(int)$tid] ?? 0) + (float)$amt, 2);
            }
            foreach ($pack['by_good'] as $gid => $amt) {
                $byGood[(int)$gid] = round((float)($byGood[(int)$gid] ?? 0) + (float)$amt, 2);
            }
            if (!empty($pack['incomplete'])) {
                $incomplete = true;
            }
        }
        if ($actualTypes !== []) {
            $skip = $normsTypes + $dpsTypes;
            $pack = self::actualMaterials($fromTs, $toTs, $skip);
            foreach ($pack['by_type'] as $tid => $amt) {
                $tid = (int)$tid;
                if ($tid > 0 && !isset($actualTypes[$tid])) {
                    continue;
                }
                $byType[$tid] = round((float)($byType[$tid] ?? 0) + (float)$amt, 2);
                if (!isset($modes[$tid])) {
                    $modes[$tid] = self::MODE_ACTUAL;
                }
            }
            foreach ($pack['by_good'] as $gid => $amt) {
                $gid = (int)$gid;
                $typeId = self::typeIdForProduct($gid);
                if ($typeId > 0 && !isset($actualTypes[$typeId])) {
                    continue;
                }
                $byGood[$gid] = round((float)($byGood[$gid] ?? 0) + (float)$amt, 2);
            }
            if (!empty($pack['incomplete'])) {
                $incomplete = true;
            }
        }
        if ($dpsTypes !== []) {
            $pack = self::dpsMaterials($fromTs, $toTs, $branchId);
            foreach ($pack['by_type'] as $tid => $amt) {
                $tid = (int)$tid;
                $byType[$tid] = round((float)($byType[$tid] ?? 0) + (float)$amt, 2);
                if (!isset($modes[$tid])) {
                    $modes[$tid] = self::MODE_DPS;
                }
            }
        }

        return [
            'by_type' => $byType,
            'by_good' => $byGood,
            'incomplete' => $incomplete,
            'modes' => $modes,
        ];
    }

    /**
     * Move type ids that create stock receipt DPS (not service COGS).
     *
     * @return array<int,bool>
     */
    public static function purchaseMoveTypeIds(): array
    {
        if (self::$purchaseTypeIds !== null) {
            return self::$purchaseTypeIds;
        }
        $out = [];
        if (!Database::tableExists('base_account_move_types')
            || !Database::columnExists('base_account_move_types', 'ID_ACT_IN_ENABLED')
        ) {
            return self::$purchaseTypeIds = $out;
        }
        $st = Database::pdo()->query(
            'SELECT ID FROM base_account_move_types WHERE ID_ACT_IN_ENABLED = 1 AND PID > 0'
        );
        $rows = $st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
        foreach ($rows as $r) {
            $id = (int)($r['ID'] ?? 0);
            if ($id > 0) {
                $out[$id] = true;
            }
        }
        return self::$purchaseTypeIds = $out;
    }

    public static function isPurchaseMoveType(int $moveTypeId): bool
    {
        return $moveTypeId > 0 && isset(self::purchaseMoveTypeIds()[$moveTypeId]);
    }

    public static function typeIdForProduct(int $productId): int
    {
        if ($productId < 1 || !Database::tableExists('base_products')) {
            return 0;
        }
        static $cache = [];
        if (array_key_exists($productId, $cache)) {
            return $cache[$productId];
        }
        $st = Database::pdo()->prepare('SELECT COALESCE(type_id, 0) FROM base_products WHERE id = ? LIMIT 1');
        $st->execute([$productId]);
        return $cache[$productId] = (int)$st->fetchColumn();
    }

    /**
     * @param array<int,bool> $onlyTypes
     * @return array{by_type:array<int,float>,by_good:array<int,float>,incomplete:bool}
     */
    private static function normsMaterials(int $fromTs, int $toTs, ?int $branchId, array $onlyTypes): array
    {
        $byType = [];
        $byGood = [];
        $incomplete = false;
        if (!self::ensureAbcdCost()) {
            return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => true];
        }
        if (!Database::tableExists('base_procedures') || !Database::tableExists('base_products')) {
            return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => false];
        }

        $sql = 'SELECT COALESCE(NULLIF(p.TYPE, 0), g.type_id, 0) AS TYPE_ID,
                       p.ID_GOOD AS GOOD_ID,
                       COUNT(*) AS CNT
                FROM base_procedures p
                LEFT JOIN base_products g ON g.id = p.ID_GOOD
                WHERE p.DTSTART >= ? AND p.DTSTART < ? AND p.ENABLED = 1
                  AND p.ID_GOOD > 0 AND p.SUMM > 0
                  AND (p.`1C_ID` IS NULL OR p.`1C_ID` <> 999)
                  AND IFNULL(p.RESTORED, 0) = 0';
        $params = [$fromTs, $toTs];
        if ($branchId !== null && $branchId > 0 && Database::columnExists('base_procedures', 'ID_BRANCH')) {
            $sql .= ' AND p.ID_BRANCH = ?';
            $params[] = $branchId;
        }
        // Repeat the SELECT expression — alias in GROUP BY breaks ONLY_FULL_GROUP_BY.
        $sql .= ' GROUP BY COALESCE(NULLIF(p.TYPE, 0), g.type_id, 0), p.ID_GOOD';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $typeId = (int)$r['TYPE_ID'];
            $goodId = (int)$r['GOOD_ID'];
            $cnt = (int)$r['CNT'];
            if ($goodId < 1 || $cnt < 1) {
                continue;
            }
            if ($typeId > 0 && !isset($onlyTypes[$typeId])) {
                continue;
            }
            if ($typeId < 1) {
                continue;
            }
            $mat = AbcdCost::materialsPerDelivery($goodId, $toTs - 1);
            $amount = round((float)$mat['amount'] * $cnt, 2);
            if (!empty($mat['incomplete'])) {
                $incomplete = true;
            }
            if ($amount == 0.0) {
                continue;
            }
            $byType[$typeId] = round((float)($byType[$typeId] ?? 0) + $amount, 2);
            $byGood[$goodId] = round((float)($byGood[$goodId] ?? 0) + $amount, 2);
        }
        return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => $incomplete];
    }

    /**
     * @param array<int,bool> $skipTypes types in norms mode (outs for their goods ignored)
     * @return array{by_type:array<int,float>,by_good:array<int,float>,incomplete:bool}
     */
    private static function actualMaterials(int $fromTs, int $toTs, array $skipTypes): array
    {
        $byType = [];
        $byGood = [];
        $incomplete = false;
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('stickers')) {
            return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => false];
        }
        if (!Database::tableExists('base_good_sticker_outs') || !Database::tableExists('base_acts2_out')) {
            return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => false];
        }

        $sql = 'SELECT o.ID_GOOD AS MATERIAL_ID, o.QTYU AS QTYU, o.SUM AS LINE_SUM,
                       a.ID_PROC AS PROC_GOOD_ID, a.DT AS ACT_DT, o.DT_CREATE AS OUT_DT
                FROM base_good_sticker_outs o
                INNER JOIN base_acts2_out a ON a.ID = o.ID_ACT
                WHERE o.DT_CREATE >= ? AND o.DT_CREATE < ?';
        $st = Database::pdo()->prepare($sql);
        $st->execute([$fromTs, $toTs]);

        $needUnitCost = self::ensureAbcdCost();
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $procGood = (int)($r['PROC_GOOD_ID'] ?? 0);
            $typeId = $procGood > 0 ? self::typeIdForProduct($procGood) : 0;
            if ($typeId > 0 && isset($skipTypes[$typeId])) {
                continue;
            }
            $lineSum = (float)($r['LINE_SUM'] ?? 0);
            $qty = (float)($r['QTYU'] ?? 0);
            $materialId = (int)($r['MATERIAL_ID'] ?? 0);
            $asOf = (int)($r['OUT_DT'] ?? $r['ACT_DT'] ?? $toTs);
            if ($lineSum <= 0 && $qty > 0 && $materialId > 0 && $needUnitCost) {
                $uc = AbcdCost::unitCost($materialId, $asOf > 0 ? $asOf : $toTs);
                $lineSum = round($qty * (float)$uc['unit_cost'], 2);
                if (($uc['source'] ?? '') === 'none') {
                    $incomplete = true;
                }
            } elseif ($lineSum <= 0 && $qty > 0 && !$needUnitCost) {
                $incomplete = true;
                $lineSum = 0.0;
            }
            if ($lineSum == 0.0) {
                continue;
            }
            $byType[$typeId] = round((float)($byType[$typeId] ?? 0) + $lineSum, 2);
            if ($procGood > 0) {
                $byGood[$procGood] = round((float)($byGood[$procGood] ?? 0) + $lineSum, 2);
            }
        }
        return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => $incomplete];
    }

    /**
     * Purchase/material DPS (ID_ACT_IN move types) by P&L direction tag.
     * Positive amounts; untagged → type 0.
     *
     * @return array{by_type:array<int,float>,by_good:array<int,float>,incomplete:bool}
     */
    private static function dpsMaterials(int $fromTs, int $toTs, ?int $branchId): array
    {
        $byType = [];
        $byGood = [];
        if (!Database::tableExists('base_account_moves')
            || !Database::columnExists('base_account_moves', 'ID_PROCEDURE_TYPE')
        ) {
            return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => false];
        }
        $purchase = self::purchaseMoveTypeIds();
        if ($purchase === []) {
            return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => false];
        }
        $ids = array_keys($purchase);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $flagSql = class_exists('EffectiveMovesSql', false)
            ? EffectiveMovesSql::moveFlagSelectSql()
            : '0 AS IS_SPLIT, 0 AS IS_REFUND, 0 AS ID_PROCEDURE_TYPE';
        $sql = 'SELECT ID, DT, ID_TYPE, ID_MOVEMENT_LINKED, DIRECTION, SUMM, ' . $flagSql . '
                  FROM base_account_moves
                 WHERE DELETED = 0 AND UNCONFIRMED = 0 AND DIRECTION < 0
                   AND DT >= ? AND DT < ?
                   AND ID_TYPE IN (' . $placeholders . ')';
        $params = array_merge([$fromTs, $toTs], $ids);
        if ($branchId !== null && $branchId > 0 && Database::columnExists('base_account_moves', 'ID_BRANCH')) {
            $sql .= ' AND ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => false];
        }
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
            if ((int)($row['ID_MOVEMENT_LINKED'] ?? 0) > 0) {
                continue;
            }
            if ((int)($row['IS_REFUND'] ?? 0) === 1) {
                continue;
            }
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
                $tid = (int)($line['type_id'] ?? 0);
                if ($tid < 1 || !isset($purchase[$tid])) {
                    continue;
                }
                $signed = (float)($line['signed'] ?? 0);
                $amt = abs($signed);
                if ($amt == 0.0) {
                    continue;
                }
                $cat = (int)($line['procedure_type_id'] ?? $dirId);
                if ($cat < 0) {
                    $cat = 0;
                }
                $byType[$cat] = round((float)($byType[$cat] ?? 0) + $amt, 2);
            }
        }
        return ['by_type' => $byType, 'by_good' => $byGood, 'incomplete' => false];
    }

    private static function ensureAbcdCost(): bool
    {
        if (class_exists('AbcdCost', false)) {
            return true;
        }
        $path = base_path('modules/abcd/lib/AbcdCost.php');
        if (!is_file($path)) {
            return false;
        }
        // Soft: load helper even if abcd module is off (pure cost math).
        require_once $path;
        return class_exists('AbcdCost', false);
    }
}
