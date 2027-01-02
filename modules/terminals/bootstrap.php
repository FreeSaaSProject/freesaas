<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/TerminalsConfig.php';
require_once __DIR__ . '/lib/JobsAuth.php';
require_once __DIR__ . '/lib/TerminalsRepository.php';
require_once __DIR__ . '/lib/BraceletsRepository.php';
require_once __DIR__ . '/lib/ClientOnecBindingsRepository.php';
require_once __DIR__ . '/lib/ClientOnecMapRepository.php';
require_once __DIR__ . '/lib/StaffBraceletsRepository.php';
require_once __DIR__ . '/lib/TermloadsRepository.php';
require_once __DIR__ . '/lib/FullstatsTicketTitle.php';
require_once __DIR__ . '/lib/FullstatsTicketTypesRepository.php';
require_once __DIR__ . '/lib/FullstatsNormalize.php';
require_once __DIR__ . '/lib/FullstatsRepository.php';
require_once __DIR__ . '/lib/TicketTypeEnums.php';
require_once __DIR__ . '/lib/TicketTypeClassifier.php';
require_once __DIR__ . '/lib/TicketsImporter.php';
require_once __DIR__ . '/lib/TicketsLongJob.php';
require_once __DIR__ . '/lib/OasisBackfillLongJob.php';
require_once __DIR__ . '/lib/FullstatsNormalizeLongJob.php';
require_once __DIR__ . '/lib/CalendarLoadOverlay.php';
require_once __DIR__ . '/lib/OnecClient.php';
require_once __DIR__ . '/lib/OnecConsole.php';
require_once __DIR__ . '/lib/TerminalBooking.php';
require_once __DIR__ . '/lib/TerminalFloorHome.php';
require_once __DIR__ . '/lib/TerminalFloorCatalog.php';
require_once __DIR__ . '/lib/TerminalFloor.php';
require_once __DIR__ . '/lib/TerminalFormGuard.php';
require_once __DIR__ . '/lib/TerminalsBiContrib.php';
require_once __DIR__ . '/lib/TerminalsAgentOps.php';
TerminalsAgentOps::register();

LongJob::register(TicketsLongJob::TYPE_IMPORT, [
    'module' => 'terminals',
    'permission' => 'terminals.sync',
    'defaults' => ['tick_seconds' => 30],
    'contexts' => [
        'ui' => ['tick_seconds' => 30],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [TicketsLongJob::class, 'onStart'],
    'tick' => [TicketsLongJob::class, 'tick'],
]);

LongJob::register(OasisBackfillLongJob::TYPE, [
    'module' => 'terminals',
    'permission' => 'terminals.edit',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [OasisBackfillLongJob::class, 'onStart'],
    'tick' => [OasisBackfillLongJob::class, 'tick'],
]);

LongJob::register(FullstatsNormalizeLongJob::TYPE, [
    'module' => 'terminals',
    'permission' => 'terminals.edit',
    'defaults' => ['tick_seconds' => 25],
    'contexts' => [
        'ui' => ['tick_seconds' => 25],
        'cli' => ['tick_seconds' => 90],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [FullstatsNormalizeLongJob::class, 'onStart'],
    'tick' => [FullstatsNormalizeLongJob::class, 'tick'],
]);

EventBus::on('bi.datasets', [TerminalsBiContrib::class, 'onDatasets']);
EventBus::on('bi.recipes', [TerminalsBiContrib::class, 'onRecipes']);
EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'terminals.fullstats',
        'module' => 'terminals',
        'permission' => 'terminals.view',
        'path' => '/terminals/fullstats',
        'label' => 'terminals.menu.fullstats',
        'params' => [
            'day' => ['type' => 'date'],
            'from' => ['type' => 'date'],
            'to' => ['type' => 'date'],
            'mark' => ['type' => 'string'],
            'q' => ['type' => 'string'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

Assets::register('terminals', [
    'css' => ['terminals.css'],
    'js' => ['phone-ru.js'],
]);

ModuleManager::registerMenuGroup('terminals.menu.group', 1300, '/terminals', '📟');

$pages = [
    '/terminals' => ['permission' => 'terminals.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/terminals/new' => ['permission' => 'terminals.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/terminals/{id}/edit' => ['permission' => 'terminals.view', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/terminals/bracelets' => ['permission' => 'terminals.view', 'methods' => ['GET', 'POST'], 'file' => 'bracelets_list.php'],
    '/terminals/bracelets/new' => ['permission' => 'terminals.edit', 'methods' => ['GET', 'POST'], 'file' => 'bracelets_edit.php'],
    '/terminals/bracelets/{id}/edit' => ['permission' => 'terminals.view', 'methods' => ['GET', 'POST'], 'file' => 'bracelets_edit.php'],
    '/terminals/onec-map' => ['permission' => 'terminals.view', 'methods' => ['GET', 'POST'], 'file' => 'onec_map_list.php'],
    '/terminals/onec-map/new' => ['permission' => 'terminals.edit', 'methods' => ['GET', 'POST'], 'file' => 'onec_map_edit.php'],
    '/terminals/onec-map/{id}/edit' => ['permission' => 'terminals.view', 'methods' => ['GET', 'POST'], 'file' => 'onec_map_edit.php'],
    '/terminals/termloads' => ['permission' => 'terminals.view', 'methods' => ['GET'], 'file' => 'termloads.php'],
    '/terminals/fullstats' => ['permission' => 'terminals.view', 'methods' => ['GET'], 'file' => 'fullstats_list.php'],
    '/terminals/fullstats/longjob' => ['permission' => 'terminals.sync', 'methods' => ['POST'], 'file' => 'longjob.php'],
    '/terminals/fullstats/oasis-backfill' => ['permission' => 'terminals.edit', 'methods' => ['POST'], 'file' => 'oasis_backfill_longjob.php'],
    '/terminals/fullstats/normalize' => ['permission' => 'terminals.edit', 'methods' => ['POST'], 'file' => 'normalize_longjob.php'],
    '/terminals/fullstats/classify' => ['permission' => 'terminals.edit', 'methods' => ['GET', 'POST'], 'file' => 'fullstats_classify.php'],
    '/terminals/fullstats/{id}/edit' => ['permission' => 'terminals.edit', 'methods' => ['GET', 'POST'], 'file' => 'fullstats_edit.php'],
    '/terminals/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/terminals/t/status' => ['permission' => 'terminals.view', 'methods' => ['GET'], 'file' => 't_status.php'],
    '/terminals/1c' => ['permission' => 'terminals.edit', 'methods' => ['GET', 'POST'], 'file' => 'onec.php'],
    '/terminals/1c/{mode}' => ['permission' => 'terminals.edit', 'methods' => ['GET', 'POST'], 'file' => 'onec.php'],
    '/terminals/floor' => ['permission' => 'terminals.edit', 'methods' => ['GET', 'POST'], 'file' => 'floor_book.php'],
    // CSRF in pages/t.php via TerminalFormGuard (WebView may drop the session cookie).
    '/t' => ['public' => true, 'csrf' => false, 'methods' => ['GET', 'POST'], 'file' => 't.php'],
    '/terminals/jobs/load' => ['public' => true, 'csrf' => false, 'methods' => ['POST'], 'file' => 'jobs_load.php'],
    '/terminals/jobs/tickets' => ['public' => true, 'csrf' => false, 'methods' => ['POST'], 'file' => 'jobs_tickets.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'terminals',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/terminals/pages/' . $file);
        },
    ];
    if (!empty($def['public'])) {
        $route['public'] = true;
    }
    if (array_key_exists('csrf', $def)) {
        $route['csrf'] = $def['csrf'];
    }
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    if (!empty($def['permission'])) {
        $route['permission'] = $def['permission'];
    }
    ModuleManager::registerRoute($path, $route);
}

BulkActions::register('terminals', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'terminals.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => TerminalsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('terminals_bracelets', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'terminals.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => BraceletsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('terminals_onec_map', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'terminals.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'id_type' => 'string',
    'run' => static function (array $ids, array $params): array {
        return ['done' => ClientOnecMapRepository::deleteByOnecIds($ids), 'skipped' => []];
    },
]);

Cron::register('terminals.load', [
    'module' => 'terminals',
    'label' => 'terminals.cron.load',
    'every' => 5,
    'standby' => 'active',
    'handler' => static function (): array {
        if (!TerminalsConfig::syncEnabled()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'sync disabled'];
        }
        if (!TerminalsConfig::onecLive()) {
            return [
                'ok' => true,
                'skipped' => 1,
                'message' => TerminalsConfig::onecEnabled() ? '1c config incomplete' : '1c disabled',
            ];
        }
        $res = OnecClient::workload();
        if (empty($res['ok'])) {
            return ['ok' => false, 'message' => (string)($res['error'] ?? '1c failed')];
        }
        $count = (int)($res['count'] ?? 0);
        $written = 0;
        if ($count > 0) {
            $minute = (int)mktime((int)date('H'), (int)date('i'), 0);
            TermloadsRepository::upsertMinute($minute, $count);
            $written = 1;
        }
        return [
            'ok' => true,
            'processed' => $written,
            'written' => $written,
            'message' => 'count=' . $count,
        ];
    },
]);

Cron::register('terminals.tickets', [
    'module' => 'terminals',
    'label' => 'terminals.cron.tickets',
    'every' => 15,
    'standby' => 'active',
    'handler' => static function (): array {
        $res = TicketsImporter::importDay(date('Y-m-d'));
        return [
            'ok' => !empty($res['ok']),
            'skipped' => (int)($res['skipped'] ?? 0),
            'processed' => (int)($res['imported'] ?? 0),
            'imported' => (int)($res['imported'] ?? 0),
            'message' => (string)($res['message'] ?? $res['error'] ?? ''),
        ];
    },
]);

Cron::register('terminals.tickets_finalize', [
    'module' => 'terminals',
    'label' => 'terminals.cron.tickets_finalize',
    'daily_at' => '02:00',
    'handler' => static function (): array {
        $yesterday = date('Y-m-d', strtotime('-1 day') ?: time());
        $res = TicketsImporter::importDay($yesterday);
        return [
            'ok' => !empty($res['ok']),
            'skipped' => (int)($res['skipped'] ?? 0),
            'processed' => (int)($res['imported'] ?? 0),
            'imported' => (int)($res['imported'] ?? 0),
            'message' => (string)($res['message'] ?? $res['error'] ?? ''),
        ];
    },
]);

// Drain IS_OASIS=0 → 2 in crumbs (schema migrate must not full-scan millions of rows).
Cron::register('terminals.oasis_backfill', [
    'module' => 'terminals',
    'label' => 'terminals.cron.oasis_backfill',
    'every' => 5,
    'handler' => static function (): array {
        if (!Database::tableExists('base_fullstats') || !FullstatsRepository::hasOasisColumn()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'no oasis column'];
        }
        $left = FullstatsRepository::oasisBackfillRemaining();
        if ($left < 1) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'already done'];
        }
        $res = FullstatsRepository::backfillOasisNotChunk(50000);
        return [
            'ok' => true,
            'processed' => (int)$res['updated'],
            'written' => (int)$res['updated'],
            'message' => 'updated=' . (int)$res['updated'] . ' remaining=' . (int)$res['remaining'],
        ];
    },
]);

Cron::register('terminals.onec_map_purge', [
    'module' => 'terminals',
    'label' => 'terminals.cron.onec_map_purge',
    'daily_at' => '03:40',
    'handler' => static function (): array {
        $days = TerminalsConfig::int('onec_map_purge_days', 3);
        if ($days < 1) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'purge disabled'];
        }
        if (!ClientOnecMapRepository::tableReady()) {
            return ['ok' => true, 'skipped' => 1, 'message' => 'no map table'];
        }
        $n = ClientOnecMapRepository::purgeWithoutServices($days);
        return [
            'ok' => true,
            'processed' => $n,
            'written' => $n,
            'message' => 'purged=' . $n . ' days=' . $days,
        ];
    },
]);

Health::register('terminals.worker_token', 'terminals', static function (): array {
    if (TerminalsConfig::workerTokenConfigured()) {
        return ['status' => 'ok', 'message' => 'worker_token configured'];
    }
    return [
        'status' => 'skipped',
        'error_code' => 'terminals_worker_token_unconfigured',
        'message' => 'terminals.worker_token missing or CHANGE_ME — jobs will reject until set',
        'meta' => ['hint' => '/terminals/settings'],
    ];
}, 'Terminals job worker token');

Health::register('terminals.onec', 'terminals', static function (): array {
    if (!TerminalsConfig::onecEnabled()) {
        return [
            'status' => 'ok',
            'message' => '1C disabled — stub/debug mode on /t (no live sale)',
            'meta' => ['hint' => '/terminals/settings', '1c_enabled' => false],
        ];
    }
    if (!TerminalsConfig::syncEnabled()) {
        return ['status' => 'ok', 'message' => 'sync disabled; 1C floor still live if credentials set'];
    }
    if (TerminalsConfig::onecReady()) {
        return ['status' => 'ok', 'message' => '1C enabled + config present'];
    }
    return [
        'status' => 'degraded',
        'message' => '1c_enabled but 1c_url/auth/apikey/terminal incomplete',
        'meta' => ['hint' => '/terminals/settings'],
    ];
}, '1C club API config');

EventBus::on('catalog.product_edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!Database::tableExists('base_products') || !Database::columnExists('base_products', 'onec_id')) {
        return $payload;
    }
    if (!class_exists(ProductsRepository::class)) {
        return $payload;
    }
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    $productOnecId = (string)($row['onec_id'] ?? '');
    ob_start();
    require __DIR__ . '/views/_product_edit_onec.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('catalog.product_edit.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $id = (int)($payload['product_id'] ?? 0);
    if ($id < 1 || !class_exists(ProductsRepository::class)) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    // Posted only while terminals section is on the form; empty clears the id.
    if (!array_key_exists('onec_id', $post)) {
        return $payload;
    }
    ProductsRepository::setOnecId($id, (string)$post['onec_id']);
    return $payload;
});

EventBus::on('core.user_edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $user = $payload['user'] ?? null;
    if (!is_array($user) || !StaffBraceletsRepository::tableReady()) {
        return $payload;
    }
    $row = StaffBraceletsRepository::findByUserId((int)($user['id'] ?? 0));
    $staffBraceletUid = $row !== null ? (string)$row['uid'] : '';
    ob_start();
    require __DIR__ . '/views/_user_edit_bracelet.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('core.user_edit.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!StaffBraceletsRepository::tableReady()) {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($id < 1) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    // Persist into terminals table only — do not patch UsersRepository $data.
    StaffBraceletsRepository::setForUser($id, trim((string)($post['staff_bracelet_uid'] ?? '')));
    return $payload;
});

EventBus::on('core.user_edit.profile', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    // Staff bracelet UID — director-only on profile card.
    if (empty($payload['can_see_sensitive'])) {
        return $payload;
    }
    $user = $payload['user'] ?? null;
    if (!is_array($user) || !StaffBraceletsRepository::tableReady()) {
        return $payload;
    }
    $row = StaffBraceletsRepository::findByUserId((int)($user['id'] ?? 0));
    $staffBraceletUid = $row !== null ? (string)$row['uid'] : '';
    ob_start();
    require __DIR__ . '/views/_user_profile_bracelet.php';
    $payload['html_channels'] = ($payload['html_channels'] ?? '') . (string)ob_get_clean();
    return $payload;
});

// Calendar day/week: chill/rest chips (own product id from terminals.ini — no hardcode in calendar).
EventBus::on('calendar.timeline.enrich', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!Auth::can('calendar.view')) {
        return $payload;
    }
    $days = is_array($payload['days'] ?? null) ? $payload['days'] : [];
    foreach ($days as $date => $day) {
        if (!is_array($day)) {
            continue;
        }
        $chips = is_array($day['chips'] ?? null) ? $day['chips'] : [];
        $day['chips'] = CalendarLoadOverlay::paintChillChips($chips);
        $days[$date] = $day;
    }
    $payload['days'] = $days;
    return $payload;
});

// Calendar day/week: therm [N] on procedure chips + hour slots; B2B ГN when >5.
EventBus::on('calendar.timeline.enrich', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!Auth::can('calendar.view')) {
        return $payload;
    }
    if (!Database::tableExists('base_termloads')) {
        return $payload;
    }
    $days = is_array($payload['days'] ?? null) ? $payload['days'] : [];
    if ($days === []) {
        return $payload;
    }
    $hours = is_array($payload['hours'] ?? null) ? $payload['hours'] : [];
    $ctx = is_array($payload['context'] ?? null) ? $payload['context'] : [];
    $now = (int)($ctx['now'] ?? time());
    $hasFullstats = Database::tableExists('base_fullstats');

    $dateList = [];
    foreach ($days as $date => $day) {
        if (!is_array($day)) {
            continue;
        }
        $dateStr = (string)($day['date'] ?? $date);
        if ($dateStr !== '' && (int)($day['ts_start'] ?? 0) > 0) {
            $dateList[] = $dateStr;
        }
    }
    if ($dateList !== []) {
        TermloadsRepository::forDays($dateList);
        if ($hasFullstats) {
            FullstatsRepository::forDays($dateList);
        }
    }

    foreach ($days as $date => $day) {
        if (!is_array($day)) {
            continue;
        }
        $dateStr = (string)($day['date'] ?? $date);
        $tsStart = (int)($day['ts_start'] ?? 0);
        if ($dateStr === '' || $tsStart <= 0) {
            continue;
        }
        $byMinute = CalendarLoadOverlay::indexTermloads(TermloadsRepository::forDay($dateStr));
        $tickets = $hasFullstats ? FullstatsRepository::forDay($dateStr) : [];
        $chips = is_array($day['chips'] ?? null) ? $day['chips'] : [];
        $day['chips'] = CalendarLoadOverlay::decorateProcChips($chips, $byMinute);
        $day['hour_marks'] = CalendarLoadOverlay::hourMarks(
            $byMinute,
            $tickets,
            $hours,
            $tsStart,
            $now
        );
        $days[$date] = $day;
    }
    $payload['days'] = $days;
    return $payload;
});

// Calendar day/week footer: oasis / adult / child ticket counts (calendar stays ticket-agnostic).
EventBus::on('calendar.day.stats', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!Auth::can('terminals.view') || !TerminalsConfig::analyticsEnabled()) {
        return $payload;
    }
    if (!Database::tableExists('base_fullstats')) {
        return $payload;
    }
    $ctx = is_array($payload['context'] ?? null) ? $payload['context'] : [];
    if (empty($ctx['show_admin_data'])) {
        return $payload;
    }
    $days = is_array($payload['days'] ?? null) ? $payload['days'] : [];
    $dateList = [];
    foreach ($days as $date => $day) {
        if (!is_array($day) || !empty($day['is_future'])) {
            continue;
        }
        $d = (string)($day['date'] ?? $date);
        if ($d !== '' && (int)($day['ts_start'] ?? 0) > 0) {
            $dateList[] = $d;
        }
    }
    if ($dateList === []) {
        return $payload;
    }
    $counts = FullstatsRepository::dayTypeCounts($dateList);
    foreach ($days as $date => $day) {
        if (!is_array($day) || !empty($day['is_future'])) {
            continue;
        }
        $d = (string)($day['date'] ?? $date);
        $c = $counts[$d] ?? null;
        if (!is_array($c)) {
            continue;
        }
        $oasis = (int)($c['oasis'] ?? 0);
        $adult = (int)($c['adult'] ?? 0);
        $child = (int)($c['child'] ?? 0);
        if ($oasis < 1 && $adult < 1 && $child < 1) {
            continue;
        }
        $sections = is_array($day['sections'] ?? null) ? $day['sections'] : [];
        $sections[] = [
            'id' => 'terminals.day_tickets',
            'module' => 'terminals',
            'order' => 35,
            'html' => View::capture('_day_stats_tickets', [
                'oasis' => $oasis,
                'adult' => $adult,
                'child' => $child,
                'date' => $d,
            ], 'terminals'),
            'data' => [
                'oasis' => $oasis,
                'adult' => $adult,
                'child' => $child,
            ],
        ];
        $day['sections'] = $sections;
        $payload['days'][$date] = $day;
    }
    return $payload;
});

EventBus::on('calendar.settings.sections', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $payload['html'] = (string)($payload['html'] ?? '') . View::capture('_calendar_slot_settings', [
        'intervalMin' => TerminalsConfig::slotIntervalMin(),
    ], 'terminals');
    return $payload;
});

EventBus::on('calendar.settings.save', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if (!isset($post['terminals_slot_settings_save'])) {
        return $payload;
    }
    TerminalsConfig::saveSlotIntervalFromPost($post);
    return $payload;
});
