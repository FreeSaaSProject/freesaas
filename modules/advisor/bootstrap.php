<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AdvisorItems.php';
require_once __DIR__ . '/lib/AdvisorStateRepository.php';
require_once __DIR__ . '/lib/AdvisorHealth.php';
require_once __DIR__ . '/lib/AdvisorChangelog.php';
require_once __DIR__ . '/lib/AdvisorRecalc.php';
require_once __DIR__ . '/lib/AdvisorCollector.php';
require_once __DIR__ . '/lib/AdvisorAgentOps.php';

Assets::register('advisor', [
    'css' => ['advisor.css'],
    'js' => ['advisor.js'],
]);

// Heavy checks (coverage, module deep steps; health is live): one step per tick, UI pumps via LongJobPanel.
LongJob::register(AdvisorRecalc::TYPE, [
    'module' => 'advisor',
    'permission' => 'advisor.view',
    'defaults' => ['tick_seconds' => 20],
    'contexts' => [
        'ui' => ['tick_seconds' => 20],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [AdvisorRecalc::class, 'onStart'],
    'tick' => [AdvisorRecalc::class, 'tick'],
]);

$pages = [
    '/advisor' => ['permission' => 'advisor.view', 'methods' => ['GET'], 'file' => 'index.php'],
    '/advisor/state' => ['permission' => 'advisor.view', 'methods' => ['POST'], 'file' => 'state.php'],
    '/advisor/longjob' => ['permission' => 'advisor.view', 'methods' => ['POST'], 'file' => 'longjob.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'advisor',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/advisor/pages/' . $file);
        },
    ]);
}

AdvisorAgentOps::register();

// Compact summary on the system Settings page (counts only; details live on /advisor).
EventBus::on('core.settings.sections', static function ($payload) {
    if (!is_array($payload) || !Auth::check() || !Auth::can('advisor.view')) {
        return $payload;
    }
    try {
        $data = AdvisorCollector::build(['user_id' => (int)Auth::userId()]);
    } catch (Throwable $e) {
        return $payload;
    }
    $payload['html'] = (string)($payload['html'] ?? '') . View::capture('_settings_summary', [
        'counts' => $data['counts'],
        'status' => $data['status'],
    ], 'advisor');
    return $payload;
});
