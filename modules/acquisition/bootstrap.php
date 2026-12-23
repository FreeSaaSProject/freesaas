<?php
declare(strict_types=1);

/**
 * Soft acquisition: first-touch sources + inquiry/call journal.
 * UI on clients/ledger/calendar only while this module is enabled.
 */

require_once __DIR__ . '/lib/PromoSourcesRepository.php';
require_once __DIR__ . '/lib/CallsRepository.php';
require_once __DIR__ . '/lib/AcquisitionClientHooks.php';
require_once __DIR__ . '/lib/AcquisitionLedgerHooks.php';
require_once __DIR__ . '/lib/AcquisitionOrdersHooks.php';
require_once __DIR__ . '/lib/AcquisitionCalendarHooks.php';
require_once __DIR__ . '/lib/AcquisitionBiContrib.php';
require_once __DIR__ . '/lib/AcquisitionActivity.php';

ModuleManager::registerMenuGroup('acquisition.menu.group', 215, '/acquisition/calls', '📣');

$pages = [
    '/acquisition/calls' => ['permission' => 'acquisition.view', 'methods' => ['GET'], 'file' => 'calls_list.php'],
    '/acquisition/calls/new' => ['permission' => 'acquisition.edit', 'methods' => ['GET', 'POST'], 'file' => 'calls_edit.php'],
    '/acquisition/calls/{id}/edit' => ['permission' => 'acquisition.edit', 'methods' => ['GET', 'POST'], 'file' => 'calls_edit.php'],
    '/acquisition/sources' => ['permission' => 'acquisition.view', 'methods' => ['GET'], 'file' => 'sources_list.php'],
    '/acquisition/sources/new' => ['permission' => 'acquisition.edit', 'methods' => ['GET', 'POST'], 'file' => 'sources_edit.php'],
    '/acquisition/sources/{id}/edit' => ['permission' => 'acquisition.edit', 'methods' => ['GET', 'POST'], 'file' => 'sources_edit.php'],
    '/acquisition/ingest' => ['permission' => 'acquisition.edit', 'methods' => ['POST'], 'file' => 'ingest.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'acquisition',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/acquisition/pages/' . $file);
        },
    ]);
}

AcquisitionClientHooks::register();
AcquisitionLedgerHooks::register();
AcquisitionOrdersHooks::register();
AcquisitionCalendarHooks::register();

EventBus::on('bi.datasets', [AcquisitionBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [AcquisitionBiContrib::class, 'onRecipes']);
EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'acquisition.calls',
        'module' => 'acquisition',
        'permission' => 'acquisition.view',
        'path' => '/acquisition/calls',
        'label' => 'acquisition.menu.calls',
        'params' => [
            'date_from' => ['type' => 'date'],
            'date_to' => ['type' => 'date'],
            'day' => ['type' => 'date'],
            'result' => ['type' => 'int'],
            'q' => ['type' => 'string'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

EventBus::on('core.entity_link', static function ($p) {
    if (!is_array($p) || !empty($p['path'])) {
        return $p;
    }
    $id = (int)($p['entity_id'] ?? 0);
    if ($id < 1 || ($p['module'] ?? '') !== 'acquisition') {
        return $p;
    }
    if (($p['entity'] ?? '') === 'call') {
        $p['path'] = '/acquisition/calls/' . $id . '/edit';
    } elseif (($p['entity'] ?? '') === 'source') {
        $p['path'] = '/acquisition/sources/' . $id . '/edit';
    }
    return $p;
});

AcquisitionActivity::register();
