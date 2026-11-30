<?php
declare(strict_types=1);

/**
 * BI datasets, in-place branch enrichment, and shipped branch comparison recipe.
 */
final class BranchesBiContrib
{
    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onDatasets($payload): array
    {
        if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)) {
            return is_array($payload) ? $payload : ['datasets' => []];
        }
        $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
        $schemaReady = BranchesRepository::tableReady();

        $list[] = BiDatasetCatalog::define('branches', t('branches.bi.dataset_branches'), 'base_branches', 'branches', [
            'period_field' => null,
            'period_kind' => null,
            'filters' => [],
            'fields' => [
                ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
                ['id' => 'name', 'col' => 'NAME', 'type' => 'string'],
                ['id' => 'code', 'col' => 'CODE', 'type' => 'string'],
                ['id' => 'enabled', 'col' => 'ENABLED', 'type' => 'int'],
            ],
            'joins' => [],
        ]);

        // Enrich any datasets already registered earlier in boot order with id_branch + join to branches.
        $enrichMap = [
            'procedures' => 'base_procedures',
            'workweeks' => 'base_workweeks',
            'orders' => 'base_orders',
            'acquisition_calls' => 'base_calls',
        ];
        foreach ($list as $idx => $ds) {
            $dsId = (string)($ds['id'] ?? '');
            if (!isset($enrichMap[$dsId])) {
                continue;
            }
            $tbl = $enrichMap[$dsId];
            if (!BranchesSchema::hasBranchColumn($tbl)) {
                continue;
            }
            $fields = is_array($ds['fields'] ?? null) ? $ds['fields'] : [];
            $hasBranchField = false;
            foreach ($fields as $f) {
                if (($f['id'] ?? '') === 'id_branch') {
                    $hasBranchField = true;
                    break;
                }
            }
            if (!$hasBranchField) {
                $fields[] = ['id' => 'id_branch', 'col' => 'ID_BRANCH', 'type' => 'int'];
                $list[$idx]['fields'] = $fields;
            }
            $joins = is_array($ds['joins'] ?? null) ? $ds['joins'] : [];
            $joins[] = ['dataset' => 'branches', 'left' => 'id_branch', 'right' => 'id'];
            $list[$idx]['joins'] = $joins;
            $filters = is_array($ds['filters'] ?? null) ? $ds['filters'] : [];
            $filters['branch'] = 'ID_BRANCH';
            $list[$idx]['filters'] = $filters;
        }

        if (ModuleManager::isEnabled('procedures')
            && BranchesSchema::hasBranchColumn('base_procedures')
        ) {
            $list[] = BiDatasetCatalog::define(
                'procedures_by_branch',
                t('branches.bi.dataset_procedures'),
                'base_procedures',
                'branches',
                [
                    'period_field' => 'DTSTART',
                    'period_kind' => 'inclusive_dt',
                    'filters' => ['branch' => 'ID_BRANCH', 'operator' => 'ID_OPERATOR'],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                        ['id' => 'dtstart', 'col' => 'DTSTART', 'type' => 'datetime'],
                        ['id' => 'summ', 'col' => 'SUMM', 'type' => 'float', 'agg' => true],
                        ['id' => 'enabled', 'col' => 'ENABLED', 'type' => 'int'],
                        ['id' => 'id_branch', 'col' => 'ID_BRANCH', 'type' => 'int'],
                        ['id' => 'id_operator', 'col' => 'ID_OPERATOR', 'type' => 'int'],
                        ['id' => 'id_user', 'col' => 'ID_USER', 'type' => 'int'],
                    ],
                    'joins' => [
                        ['dataset' => 'branches', 'left' => 'id_branch', 'right' => 'id'],
                    ],
                ]
            );
        }

        if (ModuleManager::isEnabled('workweeks')
            && BranchesSchema::hasBranchColumn('base_workweeks')
        ) {
            $list[] = BiDatasetCatalog::define(
                'workweeks_by_branch',
                t('branches.bi.dataset_workweeks'),
                'base_workweeks',
                'branches',
                [
                    'period_field' => 'DAY',
                    'period_kind' => 'day_start',
                    'filters' => ['branch' => 'ID_BRANCH', 'operator' => 'ID_OPERATOR'],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                        ['id' => 'day', 'col' => 'DAY', 'type' => 'datetime'],
                        ['id' => 'id_branch', 'col' => 'ID_BRANCH', 'type' => 'int'],
                        ['id' => 'id_operator', 'col' => 'ID_OPERATOR', 'type' => 'int'],
                        ['id' => 'hour_start', 'col' => 'HOUR_START', 'type' => 'int'],
                        ['id' => 'hour_end', 'col' => 'HOUR_END', 'type' => 'int'],
                    ],
                    'joins' => [
                        ['dataset' => 'branches', 'left' => 'id_branch', 'right' => 'id'],
                    ],
                ]
            );
        }

        if (ModuleManager::isEnabled('orders')
            && BranchesSchema::hasBranchColumn('base_orders')
        ) {
            $list[] = BiDatasetCatalog::define(
                'orders_by_branch',
                t('branches.bi.dataset_orders'),
                'base_orders',
                'branches',
                [
                    'period_field' => 'DT_CREATE',
                    'period_kind' => 'inclusive_dt',
                    'filters' => ['branch' => 'ID_BRANCH'],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                        ['id' => 'dt_create', 'col' => 'DT_CREATE', 'type' => 'datetime'],
                        ['id' => 'summ', 'col' => 'SUMM', 'type' => 'float', 'agg' => true],
                        ['id' => 'status', 'col' => 'STATUS', 'type' => 'int'],
                        ['id' => 'id_branch', 'col' => 'ID_BRANCH', 'type' => 'int'],
                    ],
                    'joins' => [
                        ['dataset' => 'branches', 'left' => 'id_branch', 'right' => 'id'],
                    ],
                ]
            );
        }

        if (ModuleManager::isEnabled('acquisition')
            && BranchesSchema::hasBranchColumn('base_calls')
        ) {
            $list[] = BiDatasetCatalog::define(
                'calls_by_branch',
                t('branches.bi.dataset_calls'),
                'base_calls',
                'branches',
                [
                    'period_field' => 'DT_CALL',
                    'period_kind' => 'inclusive_dt',
                    'filters' => ['branch' => 'ID_BRANCH'],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                        ['id' => 'dt_call', 'col' => 'DT_CALL', 'type' => 'datetime'],
                        ['id' => 'id_branch', 'col' => 'ID_BRANCH', 'type' => 'int'],
                        ['id' => 'source_id', 'col' => 'ID_SOURCE', 'type' => 'int'],
                    ],
                    'joins' => [
                        ['dataset' => 'branches', 'left' => 'id_branch', 'right' => 'id'],
                    ],
                ]
            );
        }

        if (ModuleManager::isEnabled('ledger')
            && BranchesSchema::hasBranchColumn('base_accounts')
        ) {
            $list[] = BiDatasetCatalog::define(
                'accounts_by_branch',
                t('branches.bi.dataset_accounts'),
                'base_accounts',
                'branches',
                [
                    'period_field' => null,
                    'period_kind' => null,
                    'filters' => ['branch' => 'ID_BRANCH'],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
                        ['id' => 'name', 'col' => 'NAME', 'type' => 'string'],
                        ['id' => 'id_branch', 'col' => 'ID_BRANCH', 'type' => 'int'],
                        ['id' => 'enabled', 'col' => 'ENABLED', 'type' => 'int'],
                    ],
                    'joins' => [
                        ['dataset' => 'branches', 'left' => 'id_branch', 'right' => 'id'],
                    ],
                ]
            );
            $list[] = BiDatasetCatalog::define(
                'account_moves_by_branch',
                t('branches.bi.dataset_account_moves'),
                'base_account_moves',
                'branches',
                [
                    'period_field' => 'DT',
                    'period_kind' => 'inclusive_dt',
                    'filters' => ['account' => 'ID_ACCOUNT'],
                    'fields' => [
                        ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                        ['id' => 'dt', 'col' => 'DT', 'type' => 'datetime'],
                        ['id' => 'summ', 'col' => 'SUMM', 'type' => 'float', 'agg' => true],
                        ['id' => 'direction', 'col' => 'DIRECTION', 'type' => 'int'],
                        ['id' => 'deleted', 'col' => 'DELETED', 'type' => 'int'],
                        ['id' => 'account_id', 'col' => 'ID_ACCOUNT', 'type' => 'int'],
                        ['id' => 'type_id', 'col' => 'ID_TYPE', 'type' => 'int'],
                    ],
                    'joins' => [
                        ['dataset' => 'accounts_by_branch', 'left' => 'account_id', 'right' => 'id'],
                    ],
                ]
            );
        }

        $payload['datasets'] = $list;
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onRecipes($payload): array
    {
        if (!is_array($payload)) {
            return ['recipes' => []];
        }
        $list = is_array($payload['recipes'] ?? null) ? $payload['recipes'] : [];
        $path = base_path('modules/branches/recipes/bi/branches_comparison.json');
        if (is_file($path)) {
            $list[] = ['id' => 'branches_comparison', 'module' => 'branches', 'path' => $path];
        }
        $payload['recipes'] = $list;
        return $payload;
    }
}
