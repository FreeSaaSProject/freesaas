<?php
declare(strict_types=1);

/** EventBus bi.datasets — ledger finance tables. */
final class LedgerBiContrib
{
    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onDatasets($payload)
    {
        if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)) {
            return is_array($payload) ? $payload : ['datasets' => []];
        }
        $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
        if (Database::tableExists('base_account_move_types')) {
            $list[] = BiDatasetCatalog::define(
                'account_move_types',
                'Account move types',
                'base_account_move_types',
                'ledger',
                [
                    'period_field' => null,
                    'period_kind' => null,
                    'filters' => [],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
                        ['id' => 'name', 'col' => 'NAME', 'type' => 'string'],
                        ['id' => 'pid', 'col' => 'PID', 'type' => 'int'],
                        ['id' => 'enabled', 'col' => 'ENABLED', 'type' => 'int'],
                        ['id' => 'direction', 'col' => 'DIRECTION', 'type' => 'int'],
                        ['id' => 'odds_type', 'col' => 'ID_TYPE', 'type' => 'int'],
                        ['id' => 'exclude_pl', 'col' => 'EXCLUDE_PL', 'type' => 'int'],
                        ['id' => 'is_div', 'col' => 'IS_DIV', 'type' => 'int'],
                        ['id' => 'usno_paying', 'col' => 'IS_USNO_PAYING', 'type' => 'int'],
                        ['id' => 'usno_discounting', 'col' => 'IS_USNO_DISCOUNTING', 'type' => 'int'],
                    ],
                    'joins' => [],
                ]
            );
        }
        if (Database::tableExists('base_accounts')) {
            $list[] = BiDatasetCatalog::define(
                'accounts',
                'Cash accounts',
                'base_accounts',
                'ledger',
                [
                    'period_field' => null,
                    'period_kind' => null,
                    'filters' => ['account' => 'ID'],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
                        ['id' => 'name', 'col' => 'NAME', 'type' => 'string'],
                        ['id' => 'enabled', 'col' => 'ENABLED', 'type' => 'int'],
                        ['id' => 'id_type', 'col' => 'ID_TYPE', 'type' => 'int'],
                        ['id' => 'id_branch', 'col' => 'ID_BRANCH', 'type' => 'int'],
                    ],
                    'joins' => [],
                ]
            );
        }
        if (Database::tableExists('base_account_moves')) {
            $list[] = BiDatasetCatalog::define(
                'account_moves',
                'Account moves (ДПС)',
                'base_account_moves',
                'ledger',
                [
                    'period_field' => 'DT',
                    'period_kind' => 'inclusive_dt',
                    'filters' => [
                        'account' => 'ID_ACCOUNT',
                    ],
                    // Quick charts: a transfer between own accounts is neither income nor expense.
                    'chart' => [
                        'where' => [
                            ['field' => 'deleted', 'op' => '=', 'value' => 0],
                            ['field' => 'unconfirmed', 'op' => '=', 'value' => 0],
                            ['field' => 'linked_id', 'op' => '=', 'value' => 0],
                        ],
                        'note' => 'Excluded by default: deleted, unconfirmed, transfers between own accounts (linked_id>0)',
                    ],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                        ['id' => 'dt', 'col' => 'DT', 'type' => 'datetime'],
                        ['id' => 'summ', 'col' => 'SUMM', 'type' => 'float', 'agg' => true],
                        ['id' => 'direction', 'col' => 'DIRECTION', 'type' => 'int', 'values' => [1 => 'ledger.bi.income', -1 => 'ledger.bi.expense']],
                        ['id' => 'linked_id', 'col' => 'ID_MOVEMENT_LINKED', 'type' => 'int'],
                        ['id' => 'account_id', 'col' => 'ID_ACCOUNT', 'type' => 'int'],
                        ['id' => 'type_id', 'col' => 'ID_TYPE', 'type' => 'int'],
                        ['id' => 'deleted', 'col' => 'DELETED', 'type' => 'int'],
                        ['id' => 'unconfirmed', 'col' => 'UNCONFIRMED', 'type' => 'int'],
                        ['id' => 'supplier_id', 'col' => 'ID_SUPPLIER', 'type' => 'int'],
                        ['id' => 'is_split', 'col' => 'IS_SPLIT', 'type' => 'int'],
                        ['id' => 'is_refund', 'col' => 'IS_REFUND', 'type' => 'int'],
                        ['id' => 'refund_of_move_id', 'col' => 'REFUND_OF_MOVE_ID', 'type' => 'int'],
                        ['id' => 'procedure_type_id', 'col' => 'ID_PROCEDURE_TYPE', 'type' => 'int'],
                    ],
                    'joins' => [
                        ['dataset' => 'accounts', 'left' => 'account_id', 'right' => 'id'],
                        ['dataset' => 'account_move_types', 'left' => 'type_id', 'right' => 'id'],
                    ],
                ]
            );
        }
        if (Database::tableExists('base_account_move_splits')) {
            $list[] = BiDatasetCatalog::define(
                'account_move_splits',
                'Account move splits',
                'base_account_move_splits',
                'ledger',
                [
                    'period_field' => null,
                    'period_kind' => null,
                    'filters' => [],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                        ['id' => 'move_id', 'col' => 'ID_MOVE', 'type' => 'int'],
                        ['id' => 'type_id', 'col' => 'ID_TYPE', 'type' => 'int'],
                        ['id' => 'procedure_type_id', 'col' => 'ID_PROCEDURE_TYPE', 'type' => 'int'],
                        ['id' => 'supplier_id', 'col' => 'ID_SUPPLIER', 'type' => 'int'],
                        ['id' => 'summ', 'col' => 'SUMM', 'type' => 'float', 'agg' => true],
                        ['id' => 'is_refund', 'col' => 'IS_REFUND', 'type' => 'int'],
                    ],
                    'joins' => [
                        ['dataset' => 'account_moves', 'left' => 'move_id', 'right' => 'id'],
                        ['dataset' => 'account_move_types', 'left' => 'type_id', 'right' => 'id'],
                    ],
                ]
            );
        }
        $payload['datasets'] = $list;
        return $payload;
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function onRecipes($payload)
    {
        if (!is_array($payload)) {
            return ['recipes' => []];
        }
        $list = is_array($payload['recipes'] ?? null) ? $payload['recipes'] : [];
        $path = base_path('modules/ledger/recipes/bi/dds_by_type_month.json');
        if (is_file($path)) {
            $list[] = ['id' => 'dds_by_type_month', 'module' => 'ledger', 'path' => $path];
        }
        $payload['recipes'] = $list;
        return $payload;
    }
}
