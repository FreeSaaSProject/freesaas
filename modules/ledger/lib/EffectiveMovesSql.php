<?php
declare(strict_types=1);

/**
 * Expand account moves into effective type-lines for ODDS/P&L/BI.
 * Cash stays on the parent row; type attribution uses splits when IS_SPLIT=1.
 *
 * @phpstan-type EffectiveLine array{
 *   move_id:int,
 *   split_id:int,
 *   dt:int,
 *   account_id:int,
 *   type_id:int,
 *   direction:int,
 *   summ:float,
 *   signed:float,
 *   linked_id:int,
 *   fund_movement_id:int,
 *   dt_promised:int,
 *   is_refund:int,
 *   procedure_type_id:int,
 *   supplier_id:int
 * }
 */
final class EffectiveMovesSql
{
    /**
     * Load splits for many moves: move_id => list of split rows.
     *
     * @param list<int> $moveIds
     * @return array<int, list<array<string,mixed>>>
     */
    public static function splitsByMoveIds(array $moveIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $moveIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !Database::tableExists('base_account_move_splits')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "SELECT ID, ID_MOVE, ID_TYPE, ID_PROCEDURE_TYPE, ID_SUPPLIER, SUMM, IS_REFUND,
                    DT_ACCRUAL_FROM, DT_ACCRUAL_TO, NOTE
             FROM base_account_move_splits
             WHERE ID_MOVE IN ($ph)
             ORDER BY ID ASC"
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $mid = (int)$r['ID_MOVE'];
            $out[$mid][] = [
                'id' => (int)$r['ID'],
                'move_id' => $mid,
                'type_id' => (int)$r['ID_TYPE'],
                'procedure_type_id' => (int)$r['ID_PROCEDURE_TYPE'],
                'supplier_id' => (int)$r['ID_SUPPLIER'],
                'summ' => (float)$r['SUMM'],
                'is_refund' => (int)$r['IS_REFUND'],
                'dt_accrual_from' => (int)$r['DT_ACCRUAL_FROM'],
                'dt_accrual_to' => (int)$r['DT_ACCRUAL_TO'],
                'note' => (string)$r['NOTE'],
            ];
        }
        return $out;
    }

    /**
     * Expand one parent move row into effective type-lines.
     *
     * Expected keys on $move (DB or cast): id/ID, dt/DT, account_id/ID_ACCOUNT,
     * type_id/ID_TYPE, direction/DIRECTION, summ/SUMM, linked_id/ID_MOVEMENT_LINKED,
     * fund_movement_id/ID_FUND_MOVEMENT, dt_promised/DT_PROMISED,
     * is_split/IS_SPLIT, is_refund/IS_REFUND, procedure_type_id/ID_PROCEDURE_TYPE, supplier_id/ID_SUPPLIER.
     *
     * @param array<string,mixed> $move
     * @param list<array<string,mixed>>|null $splits preloaded for this move
     * @return list<EffectiveLine>
     */
    public static function expandMove(array $move, ?array $splits = null): array
    {
        $moveId = (int)($move['id'] ?? $move['ID'] ?? 0);
        $dt = (int)($move['dt'] ?? $move['DT'] ?? 0);
        $accountId = (int)($move['account_id'] ?? $move['ID_ACCOUNT'] ?? 0);
        $direction = (int)($move['direction'] ?? $move['DIRECTION'] ?? 0);
        $linked = (int)($move['linked_id'] ?? $move['ID_MOVEMENT_LINKED'] ?? 0);
        $fundMoveId = (int)($move['fund_movement_id'] ?? $move['ID_FUND_MOVEMENT'] ?? 0);
        $dtPromised = (int)($move['dt_promised'] ?? $move['DT_PROMISED'] ?? 0);
        $parentRefund = (int)($move['is_refund'] ?? $move['IS_REFUND'] ?? 0);
        $parentProcedureType = (int)($move['procedure_type_id'] ?? $move['ID_PROCEDURE_TYPE'] ?? 0);
        $parentSupplier = (int)($move['supplier_id'] ?? $move['ID_SUPPLIER'] ?? 0);
        $isSplit = (int)($move['is_split'] ?? $move['IS_SPLIT'] ?? 0) === 1
            && is_array($splits)
            && $splits !== [];

        if (!$isSplit) {
            $typeId = (int)($move['type_id'] ?? $move['ID_TYPE'] ?? 0);
            $summ = (float)($move['summ'] ?? $move['SUMM'] ?? 0);
            return [[
                'move_id' => $moveId,
                'split_id' => 0,
                'dt' => $dt,
                'account_id' => $accountId,
                'type_id' => $typeId,
                'direction' => $direction,
                'summ' => $summ,
                'signed' => round($direction * $summ, 2),
                'linked_id' => $linked,
                'fund_movement_id' => $fundMoveId,
                'dt_promised' => $dtPromised,
                'is_refund' => $parentRefund,
                'procedure_type_id' => $parentProcedureType,
                'supplier_id' => $parentSupplier,
            ]];
        }

        $lines = [];
        foreach ($splits as $sp) {
            $summ = (float)($sp['summ'] ?? 0);
            if ($summ <= 0) {
                continue;
            }
            $lines[] = [
                'move_id' => $moveId,
                'split_id' => (int)($sp['id'] ?? 0),
                'dt' => $dt,
                'account_id' => $accountId,
                'type_id' => (int)($sp['type_id'] ?? 0),
                'direction' => $direction,
                'summ' => $summ,
                'signed' => round($direction * $summ, 2),
                'linked_id' => $linked,
                'fund_movement_id' => $fundMoveId,
                'dt_promised' => $dtPromised,
                'is_refund' => !empty($sp['is_refund']) ? 1 : $parentRefund,
                'procedure_type_id' => (int)($sp['procedure_type_id'] ?? 0) > 0
                    ? (int)$sp['procedure_type_id']
                    : $parentProcedureType,
                'supplier_id' => (int)($sp['supplier_id'] ?? 0) > 0
                    ? (int)$sp['supplier_id']
                    : $parentSupplier,
            ];
        }
        return $lines;
    }

    /**
     * SELECT fragment for optional RM-01 columns (safe before migration).
     */
    public static function moveFlagSelectSql(string $alias = ''): string
    {
        $p = $alias !== '' ? rtrim($alias, '.') . '.' : '';
        $parts = [];
        foreach (
            [
                'IS_SPLIT' => 'IS_SPLIT',
                'IS_REFUND' => 'IS_REFUND',
                'REFUND_OF_MOVE_ID' => 'REFUND_OF_MOVE_ID',
                'ID_PROCEDURE_TYPE' => 'ID_PROCEDURE_TYPE',
                'DT_LINKED_RECEIVE' => 'DT_LINKED_RECEIVE',
            ] as $col => $as
        ) {
            if (Database::columnExists('base_account_moves', $col)) {
                $parts[] = $p . $col . ' AS ' . $as;
            } else {
                $parts[] = '0 AS ' . $as;
            }
        }
        return implode(', ', $parts);
    }
}
