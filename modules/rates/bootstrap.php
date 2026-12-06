<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/RatesRepository.php';
require_once __DIR__ . '/lib/ServiceAccessParity.php';
require_once __DIR__ . '/lib/RatesSkill.php';
require_once __DIR__ . '/lib/RatesAssistantPreview.php';
require_once __DIR__ . '/lib/StaffPlansRepository.php';

EventBus::on('bi.datasets', static function ($payload) {
    if (!is_array($payload) || !class_exists('BiDatasetCatalog', false)
        || !Database::tableExists('base_staff_plans')
    ) {
        return is_array($payload) ? $payload : ['datasets' => []];
    }
    $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
    $list[] = BiDatasetCatalog::define('staff_plans', 'Staff month plans', 'base_staff_plans', 'rates', [
        'period_field' => null,
        'period_kind' => null,
        'filters' => ['operator' => 'ID_OPERATOR'],
        'fields' => [
            ['id' => 'id', 'col' => 'ID', 'type' => 'int'],
            ['id' => 'id_operator', 'col' => 'ID_OPERATOR', 'type' => 'int'],
            ['id' => 'period_ym', 'col' => 'PERIOD_YM', 'type' => 'string'],
            ['id' => 'plan_sum', 'col' => 'PLAN_SUM', 'type' => 'float', 'agg' => true],
            ['id' => 'norm_rub_hour', 'col' => 'NORM_RUB_HOUR', 'type' => 'float'],
        ],
        'joins' => [
            ['dataset' => 'users_staff', 'left' => 'id_operator', 'right' => 'id'],
        ],
    ]);
    $payload['datasets'] = $list;
    return $payload;
});

EventBus::on('bi.recipes', static function ($payload) {
    if (!is_array($payload)) {
        return ['recipes' => []];
    }
    $list = is_array($payload['recipes'] ?? null) ? $payload['recipes'] : [];
    $path = base_path('modules/rates/recipes/bi/staff_plan_fact.json');
    if (is_file($path)) {
        $list[] = ['id' => 'staff_plan_fact', 'module' => 'rates', 'path' => $path];
    }
    $payload['recipes'] = $list;
    return $payload;
});

Assets::register('rates', [
    'css' => ['assets/css/rates.css'],
]);

$pages = [
    '/rates' => ['permission' => 'rates.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/rates/new' => ['permission' => 'rates.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/rates/{id}/edit' => ['permission' => 'rates.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/rates/skill' => ['permission' => 'rates.edit', 'methods' => ['GET', 'POST'], 'file' => 'skill.php'],
    '/rates/plans' => ['permission' => 'rates.view', 'methods' => ['GET'], 'file' => 'plans_list.php'],
    '/rates/plans/new' => ['permission' => 'rates.edit', 'methods' => ['GET', 'POST'], 'file' => 'plans_edit.php'],
    '/rates/plans/{id}/edit' => ['permission' => 'rates.edit', 'methods' => ['GET', 'POST'], 'file' => 'plans_edit.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'rates',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/rates/pages/' . $file);
        },
    ]);
}

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return is_array($payload) ? $payload : [];
    }
    return RatesAssistantPreview::onWritePreview($payload);
});

EventBus::on('assistant.system.hints', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $opIds = is_array($payload['op_ids'] ?? null) ? $payload['op_ids'] : [];
    $want = false;
    foreach ($opIds as $id) {
        $id = (string)$id;
        if ($id === 'rates.skill.grant' || $id === 'rates.skill.revoke'
            || $id === 'rates.skill.diagnose' || $id === 'rates.skill.search'
            || strpos($id, 'rates.skill.') === 0
        ) {
            $want = true;
            break;
        }
    }
    if (!$want) {
        return $payload;
    }
    $hints = is_array($payload['hints'] ?? null) ? $payload['hints'] : [];
    $hints[] = t('rates.assistant.hint');
    $payload['hints'] = $hints;
    return $payload;
});

// Soft integration with `budget`: month plan sums per specialist come from the income plan.
EventBus::on('budget.income.saved', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $ym = trim((string)($payload['ym'] ?? ''));
    $byStaffAll = $payload['by_staff_all'] ?? null;
    if ($ym !== '' && is_array($byStaffAll)) {
        StaffPlansRepository::applyBudget($ym, $byStaffAll);
    }
    return $payload;
});

BulkActions::register('rates', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'rates.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => RatesRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('rates', 'copy', [
    'label' => 'rates.bulk.copy',
    'permission' => 'rates.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => RatesRepository::copyByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('rates', 'zerofill', [
    'label' => 'rates.bulk.zerofill',
    'permission' => 'rates.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => RatesRepository::zerofillByIds($ids), 'skipped' => []];
    },
]);
