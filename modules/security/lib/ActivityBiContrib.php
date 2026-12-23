<?php
declare(strict_types=1);

/**
 * Contributes activity_days, activity_daily, activity_targets, and activity_log datasets
 * plus shipped workday productivity recipes to the BI engine.
 */
final class ActivityBiContrib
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
        if (!ActivityRepository::tablesReady()) {
            return $payload;
        }
        $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];

        $list[] = BiDatasetCatalog::define(
            'activity_targets',
            'Activity target dictionary',
            'base_activity_targets',
            'security',
            [
                'period_field' => null,
                'period_kind' => null,
                'filters' => [],
                'fields' => [
                    ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
                    ['id' => 'module', 'col' => 'MODULE', 'type' => 'string'],
                    ['id' => 'entity', 'col' => 'ENTITY', 'type' => 'string'],
                ],
                'joins' => [],
            ]
        );

        $list[] = BiDatasetCatalog::define(
            'activity_days',
            'Staff workday summaries',
            'base_activity_days',
            'security',
            [
                'period_field' => 'YMD',
                'period_kind' => 'date_ymd',
                'filters' => [
                    'admin' => 'ID_USER',
                ],
                'fields' => [
                    ['id' => 'ymd', 'col' => 'YMD', 'type' => 'string'],
                    ['id' => 'user_id', 'col' => 'ID_USER', 'type' => 'int'],
                    ['id' => 'first_ts', 'col' => 'FIRST_TS', 'type' => 'int'],
                    ['id' => 'last_ts', 'col' => 'LAST_TS', 'type' => 'int'],
                    ['id' => 'span_min', 'col' => 'SPAN_MIN', 'type' => 'int', 'agg' => true],
                    ['id' => 'active_min', 'col' => 'ACTIVE_MIN', 'type' => 'int', 'agg' => true],
                    ['id' => 'total_actions', 'col' => 'TOTAL_ACTIONS', 'type' => 'int', 'agg' => true],
                    ['id' => 'views_cnt', 'col' => 'VIEWS_CNT', 'type' => 'int', 'agg' => true],
                    ['id' => 'creates_cnt', 'col' => 'CREATES_CNT', 'type' => 'int', 'agg' => true],
                    ['id' => 'updates_cnt', 'col' => 'UPDATES_CNT', 'type' => 'int', 'agg' => true],
                    ['id' => 'deletes_cnt', 'col' => 'DELETES_CNT', 'type' => 'int', 'agg' => true],
                    ['id' => 'calls_cnt', 'col' => 'CALLS_CNT', 'type' => 'int', 'agg' => true],
                    ['id' => 'clients_touched', 'col' => 'CLIENTS_TOUCHED', 'type' => 'int', 'agg' => true],
                    ['id' => 'deals_touched', 'col' => 'DEALS_TOUCHED', 'type' => 'int', 'agg' => true],
                    ['id' => 'entities_touched', 'col' => 'ENTITIES_TOUCHED', 'type' => 'int', 'agg' => true],
                ],
                'joins' => [
                    ['dataset' => 'users_staff', 'left' => 'user_id', 'right' => 'id'],
                ],
            ]
        );

        $list[] = BiDatasetCatalog::define(
            'activity_daily',
            'Staff daily activity by entity and op',
            'base_activity_daily',
            'security',
            [
                'period_field' => 'YMD',
                'period_kind' => 'date_ymd',
                'filters' => [
                    'admin' => 'ID_USER',
                ],
                'fields' => [
                    ['id' => 'ymd', 'col' => 'YMD', 'type' => 'string'],
                    ['id' => 'user_id', 'col' => 'ID_USER', 'type' => 'int'],
                    ['id' => 'target_id', 'col' => 'ID_TARGET', 'type' => 'int'],
                    ['id' => 'op', 'col' => 'OP', 'type' => 'int'],
                    ['id' => 'events_cnt', 'col' => 'EVENTS_CNT', 'type' => 'int', 'agg' => true],
                    ['id' => 'unique_entities', 'col' => 'UNIQUE_ENTITIES', 'type' => 'int', 'agg' => true],
                ],
                'joins' => [
                    ['dataset' => 'users_staff', 'left' => 'user_id', 'right' => 'id'],
                    ['dataset' => 'activity_targets', 'left' => 'target_id', 'right' => 'id'],
                ],
            ]
        );

        $list[] = BiDatasetCatalog::define(
            'activity_log',
            'Staff raw activity events (within TTL)',
            'base_journal_activity',
            'security',
            [
                'period_field' => 'TS',
                'period_kind' => 'inclusive_dt',
                'filters' => [
                    'admin' => 'ID_USER',
                ],
                'fields' => [
                    ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
                    ['id' => 'ts', 'col' => 'TS', 'type' => 'datetime'],
                    ['id' => 'user_id', 'col' => 'ID_USER', 'type' => 'int'],
                    ['id' => 'target_id', 'col' => 'ID_TARGET', 'type' => 'int'],
                    ['id' => 'op', 'col' => 'OP', 'type' => 'int'],
                    ['id' => 'entity_id', 'col' => 'ID_ENTITY', 'type' => 'int'],
                    ['id' => 'cnt', 'col' => 'CNT', 'type' => 'int', 'agg' => true],
                    ['id' => 'channel', 'col' => 'CHANNEL', 'type' => 'int'],
                ],
                'joins' => [
                    ['dataset' => 'users_staff', 'left' => 'user_id', 'right' => 'id'],
                    ['dataset' => 'activity_targets', 'left' => 'target_id', 'right' => 'id'],
                ],
            ]
        );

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
        $dir = base_path('modules/security/recipes/bi');
        foreach (['staff_workday_kpi', 'staff_entity_mix'] as $id) {
            $path = $dir . '/' . $id . '.json';
            if (is_file($path)) {
                $list[] = [
                    'id' => $id,
                    'module' => 'security',
                    'path' => $path,
                ];
            }
        }
        $payload['recipes'] = $list;
        return $payload;
    }
}
