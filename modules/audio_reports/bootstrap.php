<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/AudioDayBounds.php';
require_once __DIR__ . '/lib/CalendarAggregates.php';
require_once __DIR__ . '/lib/CalendarHooks.php';
require_once __DIR__ . '/lib/CollectionsRepository.php';
require_once __DIR__ . '/lib/SummaryExternal.php';
require_once __DIR__ . '/lib/SummaryComputed.php';
require_once __DIR__ . '/lib/SummaryProgress.php';
require_once __DIR__ . '/lib/SummariesRepository.php';
require_once __DIR__ . '/lib/SummaryCatalog.php';
require_once __DIR__ . '/lib/SummaryRunner.php';
require_once __DIR__ . '/lib/SummaryRenderer.php';
require_once __DIR__ . '/lib/DayRatingReport.php';
require_once __DIR__ . '/lib/DayQualityMetrics.php';
require_once __DIR__ . '/lib/DayQualityReport.php';
require_once __DIR__ . '/lib/ReparseCost.php';
require_once __DIR__ . '/lib/DayReparse.php';
require_once __DIR__ . '/lib/AudioReportsBiContrib.php';
require_once __DIR__ . '/lib/AudioReportsAgentOps.php';

AudioReportsAgentOps::register();

EventBus::on('bi.datasets', [AudioReportsBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [AudioReportsBiContrib::class, 'onRecipes']);
EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'audio_reports.calendar',
        'module' => 'audio_reports',
        'permission' => 'audio_reports.view',
        'path' => '/audio/calendar',
        'label' => 'audio_reports.menu.calendar',
        'params' => [
            'year' => ['type' => 'int'],
            'month' => ['type' => 'int'],
            'admin' => ['type' => 'int'],
            'badge' => ['type' => 'int'],
            'position' => ['type' => 'int'],
            'scripts' => ['type' => 'int'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

Assets::register('audio_reports', [
    'css' => ['audio_reports.css'],
    'js' => ['audio_reports.js'],
]);

$pages = [
    '/audio/calendar' => ['permission' => 'audio_reports.view', 'methods' => ['GET', 'POST'], 'file' => 'calendar.php'],
    '/audio/calendar/day-report' => ['permission' => 'audio_reports.view', 'methods' => ['GET'], 'file' => 'day_report.php'],
    '/audio/calendar/reparse' => ['permission' => 'audio_reports.edit', 'methods' => ['GET', 'POST'], 'file' => 'calendar_reparse.php'],
    '/audio/collections' => ['permission' => 'audio_reports.collections', 'methods' => ['GET', 'POST'], 'file' => 'collections.php'],
    // Detail: directors/admins only — masseurs keep calendar/day-report aggregates.
    '/audio/collections/{id}' => [
        'permission' => 'audio_reports.collections',
        'capability' => 'SHOW_ADMINISTRATOR_DATA',
        'methods' => ['GET'],
        'file' => 'collections.php',
    ],
    '/audio/summaries' => ['permission' => 'audio_reports.summaries', 'methods' => ['GET', 'POST'], 'file' => 'summaries.php'],
    '/audio/summaries/new' => ['permission' => 'audio_reports.edit', 'methods' => ['GET', 'POST'], 'file' => 'summaries.php'],
    '/audio/summaries/work' => ['permission' => 'audio_reports.summaries', 'methods' => ['GET', 'POST'], 'file' => 'summaries_work.php'],
    '/audio/summaries/{id}' => ['permission' => 'audio_reports.summaries', 'methods' => ['GET', 'POST'], 'file' => 'summaries.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'audio_reports',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/audio_reports/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = (string)$def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

// Agent twins of the calendar Re-® button (JSON, POST): recount only / recount + day reports and bonuses.
foreach ([
    '/audio/calendar/reparse/recount' => DayReparse::MODE_RECOUNT,
    '/audio/calendar/reparse/full' => DayReparse::MODE_FULL,
] as $path => $mode) {
    ModuleManager::registerRoute($path, [
        'module' => 'audio_reports',
        'methods' => ['POST'],
        'permission' => 'audio_reports.edit',
        'handler' => static function () use ($mode): void {
            DayReparse::respond($mode);
        },
    ]);
}

BulkActions::register('audio_collections', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'audio_reports.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => CollectionsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

EventBus::on('audio.settings.sections', static function ($payload) {
    if (!is_array($payload)) {
        $payload = ['html' => ''];
    }
    if (!Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $bounds = AudioDayBounds::read();
    if (!isset($payload['sections']) || !is_array($payload['sections'])) {
        $payload['sections'] = [];
    }
    $payload['sections'][] = [
        'id' => 'day_bounds',
        'title' => 'audio_reports.settings.day_bounds',
        'weight' => 50,
        'html' => View::capture('_settings_day_bounds', [
            'bounds' => $bounds,
        ], 'audio_reports'),
    ];
    return $payload;
});

EventBus::on('audio.settings.save', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if (!isset($post['audio_day_bounds_save'])) {
        return $payload;
    }
    AudioDayBounds::save([
        'hourStartOffRate' => (int)($post['hourStartOffRate'] ?? 9),
        'minStartOffRate' => (int)($post['minStartOffRate'] ?? 0),
        'hourEndOffRate' => (int)($post['hourEndOffRate'] ?? 22),
        'minEndOffRate' => (int)($post['minEndOffRate'] ?? 0),
        'hourStartOffRecord' => (int)($post['hourStartOffRecord'] ?? 9),
        'minStartOffRecord' => (int)($post['minStartOffRecord'] ?? 0),
        'hourEndOffRecord' => (int)($post['hourEndOffRecord'] ?? 22),
        'minEndOffRecord' => (int)($post['minEndOffRecord'] ?? 0),
        'transcriptPadSpeech' => (int)($post['transcriptPadSpeech'] ?? 0),
    ]);
    return $payload;
});
