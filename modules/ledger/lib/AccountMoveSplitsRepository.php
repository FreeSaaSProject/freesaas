<?php
declare(strict_types=1);

/** Child type-lines of a split DPS (RM-01). */
final class AccountMoveSplitsRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_account_move_splits');
    }

    /**
     * @return list<array{
     *   id:int,move_id:int,type_id:int,procedure_type_id:int,supplier_id:int,
     *   summ:float,is_refund:int,dt_accrual_from:int,dt_accrual_to:int,note:string
     * }>
     */
    public static function listForMove(int $moveId): array
    {
        if ($moveId < 1 || !self::tableReady()) {
            return [];
        }
        $map = EffectiveMovesSql::splitsByMoveIds([$moveId]);
        return $map[$moveId] ?? [];
    }

    /**
     * Normalize POST / JSON splits payload.
     *
     * @param mixed $raw
     * @return list<array{type_id:int,procedure_type_id:int,supplier_id:int,summ:float,is_refund:int,dt_accrual_from:int,dt_accrual_to:int,note:string}>
     */
    public static function normalizeList($raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        // HTML form: splits[0][type_id], splits[0][summ], …
        $rows = array_is_list($raw) ? $raw : array_values($raw);
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $typeId = (int)($row['type_id'] ?? 0);
            $summ = money_parse((string)($row['summ'] ?? '0'));
            if ($typeId < 1 || $summ <= 0) {
                continue;
            }
            $out[] = [
                'type_id' => $typeId,
                'procedure_type_id' => max(0, (int)($row['procedure_type_id'] ?? 0)),
                'supplier_id' => max(0, (int)($row['supplier_id'] ?? 0)),
                'summ' => round($summ, 2),
                'is_refund' => !empty($row['is_refund']) ? 1 : 0,
                'dt_accrual_from' => self::parseOptionalTs($row['dt_accrual_from'] ?? 0),
                'dt_accrual_to' => self::parseOptionalTs($row['dt_accrual_to'] ?? 0),
                'note' => mb_substr(trim((string)($row['note'] ?? '')), 0, 500),
            ];
        }
        return $out;
    }

    /**
     * Replace all splits for a move. Empty list clears split flag.
     * Caller must already be inside a transaction when combining with move save.
     *
     * @param list<array{type_id:int,procedure_type_id:int,supplier_id:int,summ:float,is_refund:int,dt_accrual_from:int,dt_accrual_to:int,note:string}> $splits
     */
    public static function replaceForMove(int $moveId, float $parentSumm, array $splits): void
    {
        if ($moveId < 1 || !self::tableReady()) {
            return;
        }
        if ($splits === []) {
            self::deleteForMove($moveId);
            self::setParentSplitFlag($moveId, 0);
            return;
        }
        $sum = 0.0;
        foreach ($splits as $sp) {
            $sum += (float)$sp['summ'];
        }
        $sum = round($sum, 2);
        $parent = round($parentSumm, 2);
        if (abs($sum - $parent) > 0.009) {
            throw new InvalidArgumentException(t('ledger.moves.err.split_sum', [
                'split' => number_format($sum, 2, '.', ''),
                'move' => number_format($parent, 2, '.', ''),
            ]));
        }
        foreach ($splits as $sp) {
            if (!AccountMoveTypesRepository::find((int)$sp['type_id'])) {
                throw new InvalidArgumentException(t('ledger.moves.err.type'));
            }
        }

        $pdo = Database::pdo();
        $del = $pdo->prepare('DELETE FROM base_account_move_splits WHERE ID_MOVE = ?');
        $del->execute([$moveId]);
        $ins = $pdo->prepare(
            'INSERT INTO base_account_move_splits
             (ID_MOVE, ID_TYPE, ID_PROCEDURE_TYPE, ID_SUPPLIER, SUMM, IS_REFUND, DT_ACCRUAL_FROM, DT_ACCRUAL_TO, NOTE)
             VALUES (?,?,?,?,?,?,?,?,?)'
        );
        foreach ($splits as $sp) {
            $ins->execute([
                $moveId,
                (int)$sp['type_id'],
                (int)$sp['procedure_type_id'],
                (int)$sp['supplier_id'],
                (float)$sp['summ'],
                (int)$sp['is_refund'],
                (int)$sp['dt_accrual_from'],
                (int)$sp['dt_accrual_to'],
                (string)$sp['note'],
            ]);
        }
        self::setParentSplitFlag($moveId, 1);
        // Keep parent ID_TYPE aligned with first split for list filters.
        $firstType = (int)$splits[0]['type_id'];
        $st = $pdo->prepare('UPDATE base_account_moves SET ID_TYPE = ? WHERE ID = ? AND DELETED = 0');
        $st->execute([$firstType, $moveId]);
    }

    public static function deleteForMove(int $moveId): void
    {
        if ($moveId < 1 || !self::tableReady()) {
            return;
        }
        $st = Database::pdo()->prepare('DELETE FROM base_account_move_splits WHERE ID_MOVE = ?');
        $st->execute([$moveId]);
    }

    private static function setParentSplitFlag(int $moveId, int $isSplit): void
    {
        if (!Database::columnExists('base_account_moves', 'IS_SPLIT')) {
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves SET IS_SPLIT = ?, ID_USER_UPDATE = ?, DT_UPDATE = ? WHERE ID = ? AND DELETED = 0'
        );
        $st->execute([$isSplit ? 1 : 0, Auth::userId() ?: 0, time(), $moveId]);
    }

    /** @param mixed $raw */
    private static function parseOptionalTs($raw): int
    {
        if (is_int($raw) || (is_string($raw) && ctype_digit($raw))) {
            return max(0, (int)$raw);
        }
        $s = trim((string)$raw);
        if ($s === '') {
            return 0;
        }
        $ts = strtotime(str_replace('T', ' ', $s));
        return $ts !== false ? max(0, $ts) : 0;
    }
}
