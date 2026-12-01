<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ActivityConfig.php';
require_once __DIR__ . '/lib/ActivityTargets.php';
require_once __DIR__ . '/lib/ActivityRollup.php';
require_once __DIR__ . '/lib/ActivityCollector.php';
require_once __DIR__ . '/lib/ActivityRepository.php';
require_once __DIR__ . '/lib/ActivityBiContrib.php';

Assets::register('activity', [
    'css' => ['activity.css'],
]);

$pages = [
    '/activity' => [
        'permission' => 'activity.view',
        'methods' => ['GET'],
        'file' => 'summary.php',
    ],
    '/activity/day' => [
        'permission' => 'activity.view',
        'methods' => ['GET'],
        'file' => 'day.php',
    ],
    '/activity/settings' => [
        'permission' => 'activity.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'activity',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/activity/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

ActivityCollector::register();

Cron::register('activity.rollup', [
    'module' => 'activity',
    'label' => 'activity.cron.rollup',
    'every' => 30,
    'handler' => [ActivityRollup::class, 'cronRollup'],
]);

Cron::register('activity.prune', [
    'module' => 'activity',
    'label' => 'activity.cron.prune',
    'daily_at' => '03:40',
    'handler' => [ActivityRollup::class, 'cronPrune'],
]);

EventBus::on('bi.datasets', [ActivityBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [ActivityBiContrib::class, 'onRecipes']);
