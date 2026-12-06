<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ReconsDayBoard.php';

EventBus::on('bi.datasets', static function ($payload) {
    if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)
        || !Database::tableExists('base_account_reconciliations')
    ) {
        return is_array($payload) ? $payload : ['datasets' => []];
    }
    $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
    $list[] = BiDatasetCatalog::define('recons', 'Account reconciliations', 'base_account_reconciliations', 'recons', [
        'period_field' => 'DT_RECONCILIATION',
        'period_kind' => 'inclusive_dt',
        'filters' => ['account' => 'ID_ACCOUNT'],
        'fields' => [
            ['id' => 'id', 'col' => 'ID', 'type' => 'int', 'agg' => true],
            ['id' => 'dt', 'col' => 'DT_RECONCILIATION', 'type' => 'datetime'],
            ['id' => 'account_id', 'col' => 'ID_ACCOUNT', 'type' => 'int'],
            ['id' => 'bank_balance', 'col' => 'BANK_BALANCE', 'type' => 'float', 'agg' => true],
            ['id' => 'system_balance', 'col' => 'SYSTEM_BALANCE', 'type' => 'float', 'agg' => true],
            ['id' => 'disabled', 'col' => 'DISABLED', 'type' => 'int'],
        ],
        'joins' => [],
    ]);
    $payload['datasets'] = $list;
    return $payload;
});

Assets::register('recons', [
    'css' => ['recons.css'],
    'js' => ['cash_calc.js'],
]);

EventBus::on('assistant.system.hints', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $ids = is_array($payload['op_ids'] ?? null) ? $payload['op_ids'] : [];
    $hints = is_array($payload['hints'] ?? null) ? $payload['hints'] : [];
    if (isset($ids['recons.day']) || isset($ids['recons.day.write'])) {
        $hints[] = t('recons.assistant.hint');
    } elseif (empty($payload['group_mode'])) {
        $hints[] = t('recons.assistant.hint_absent');
    }
    $payload['hints'] = $hints;
    return $payload;
});

ModuleManager::registerRoute('/recons', [
    'module' => 'recons',
    'methods' => ['GET'],
    'permission' => 'recons.view',
    'handler' => static function (): void {
        redirect('/recons/day');
    },
]);

ModuleManager::registerRoute('/recons/day', [
    'module' => 'recons',
    'methods' => ['GET', 'POST'],
    'permission' => 'recons.view',
    'handler' => static function (): void {
        require base_path('modules/recons/pages/day.php');
    },
]);
