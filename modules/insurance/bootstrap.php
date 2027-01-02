<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/InsuranceKindsRepository.php';
require_once __DIR__ . '/lib/InsuranceAgreementsRepository.php';
require_once __DIR__ . '/lib/InsurancePoliciesRepository.php';
require_once __DIR__ . '/lib/InsuranceVisitsRepository.php';

ModuleManager::registerMenuGroup('insurance.menu.group', 450, '/insurance', '🪪');

$pages = [
    '/insurance' => ['permission' => 'insurance.view', 'methods' => ['GET'], 'file' => 'policies.php'],
    '/insurance/new' => ['permission' => 'insurance.edit', 'methods' => ['GET', 'POST'], 'file' => 'policy_edit.php'],
    '/insurance/{id}/edit' => ['permission' => 'insurance.edit', 'methods' => ['GET', 'POST'], 'file' => 'policy_edit.php'],
    '/insurance/kinds' => ['permission' => 'insurance.view', 'methods' => ['GET'], 'file' => 'kinds.php'],
    '/insurance/kinds/new' => ['permission' => 'insurance.edit', 'methods' => ['GET', 'POST'], 'file' => 'kind_edit.php'],
    '/insurance/kinds/{id}/edit' => ['permission' => 'insurance.edit', 'methods' => ['GET', 'POST'], 'file' => 'kind_edit.php'],
    '/insurance/agreements' => ['permission' => 'insurance.view', 'methods' => ['GET'], 'file' => 'agreements.php'],
    '/insurance/agreements/new' => ['permission' => 'insurance.edit', 'methods' => ['GET', 'POST'], 'file' => 'agreement_edit.php'],
    '/insurance/agreements/{id}/edit' => ['permission' => 'insurance.edit', 'methods' => ['GET', 'POST'], 'file' => 'agreement_edit.php'],
    '/insurance/visits' => ['permission' => 'insurance.view', 'methods' => ['GET'], 'file' => 'visits.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'insurance',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/insurance/pages/' . $file);
        },
    ]);
}

BulkActions::register('insurance', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'insurance.edit',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => InsurancePoliciesRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
BulkActions::register('insurance_kinds', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'insurance.edit',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => InsuranceKindsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
BulkActions::register('insurance_agreements', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'insurance.edit',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => InsuranceAgreementsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
