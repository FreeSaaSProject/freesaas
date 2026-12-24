<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/LikespaConfig.php';
require_once __DIR__ . '/lib/TermScansRepository.php';
require_once __DIR__ . '/lib/TermScanCollect.php';
require_once __DIR__ . '/lib/PromoterBonus.php';
require_once __DIR__ . '/lib/DopsStats.php';
require_once __DIR__ . '/lib/CalendarOverlay.php';
require_once __DIR__ . '/lib/ProcedureRestoresRepository.php';
require_once __DIR__ . '/lib/EmployeeProcedureSettle.php';
require_once __DIR__ . '/lib/SystemFlyerPromo.php';
require_once __DIR__ . '/lib/TerminalDiscount.php';
require_once __DIR__ . '/lib/FreeTicket.php';
require_once __DIR__ . '/lib/LikespaLegacyApi.php';
require_once __DIR__ . '/lib/ProcedureFloorLinks.php';
require_once __DIR__ . '/lib/StaffDebtsRunner.php';
require_once __DIR__ . '/lib/LikespaTipStaff.php';

Assets::register('likespa', [
    'css' => ['likespa.css'],
]);

ModuleManager::registerMenuGroup('likespa.menu.group', 1200, '/likespa/term-scans', '♨️');

$pages = [
    '/likespa/term-scans' => [
        'permission' => 'likespa.view',
        'methods' => ['GET'],
        'file' => 'term_scans.php',
    ],
    '/likespa/restores' => [
        'permission' => 'likespa.restores',
        'methods' => ['GET', 'POST'],
        'file' => 'restores.php',
    ],
    '/likespa/restores/new' => [
        'permission' => 'likespa.restores',
        'methods' => ['GET', 'POST'],
        'file' => 'restore_edit.php',
    ],
    '/likespa/restores/{id}/edit' => [
        'permission' => 'likespa.restores',
        'methods' => ['GET', 'POST'],
        'file' => 'restore_edit.php',
    ],
    '/likespa/staff-debts' => [
        'permission' => 'likespa.edit',
        'methods' => ['GET', 'POST'],
        'file' => 'staff_debts.php',
    ],
    '/likespa/settings' => [
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
    '/likespa/legacy-api/status' => [
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET'],
        'file' => 'legacy_api_status.php',
    ],
    // Legacy likespa.ru/m QR target (trailing slash is normalized by request_path()).
    '/m' => [
        'public' => true,
        'methods' => ['GET'],
        'file' => 'm.php',
    ],
    // Always registered; handlers 503 when legacy_api_enabled=0 (check-routes / cutover).
    '/api_termy.php' => [
        'public' => true,
        'methods' => ['GET'],
        'file' => 'api_termy.php',
    ],
    '/api.php' => [
        'public' => true,
        'methods' => ['GET'],
        'file' => 'api_full.php',
    ],
    '/api1c.php' => [
        'public' => true,
        'csrf' => false, // terminal/1C clients; no session CSRF token
        'methods' => ['GET', 'POST', 'PUT', 'PATCH'],
        'file' => 'api1c.php',
    ],
    // Legacy PATH_INFO: /api1c.php/client_by_card (physical stub + PATH_INFO parity).
    '/api1c.php/{*path}' => [
        'public' => true,
        'csrf' => false,
        'methods' => ['GET', 'POST', 'PUT', 'PATCH'],
        'file' => 'api1c.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'likespa',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/likespa/pages/' . $file);
        },
    ];
    if (!empty($def['public'])) {
        $route['public'] = true;
    }
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    if (!empty($def['permission'])) {
        $route['permission'] = $def['permission'];
    }
    if (array_key_exists('csrf', $def)) {
        $route['csrf'] = $def['csrf'];
    }
    ModuleManager::registerRoute($path, $route);
}

Cron::register('likespa.staff_debts', [
    'module' => 'likespa',
    'label' => 'likespa.cron.staff_debts',
    'daily_at' => LikespaConfig::staffDebtsDailyAt(),
    'handler' => static function (): array {
        $r = StaffDebtsRunner::run();
        return [
            'ok' => !empty($r['ok']),
            'processed' => (int)($r['posted'] ?? 0),
            'skipped' => (int)($r['skipped'] ?? 0),
            'message' => (string)($r['message'] ?? ''),
            'scanned' => (int)($r['scanned'] ?? 0),
            'with_debt' => (int)($r['with_debt'] ?? 0),
            'errors' => (int)($r['errors'] ?? 0),
        ];
    },
]);

EventBus::on('sites.diagnose', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $diag = LikespaLegacyApi::diagnose();
    $payload['likespa_legacy_api'] = $diag;
    if (!empty($diag['issues']) && is_array($payload['issues'] ?? null)) {
        foreach ($diag['issues'] as $issue) {
            $payload['issues'][] = 'likespa_legacy:' . $issue;
        }
    }
    return $payload;
});

BulkActions::register('likespa_restores', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'likespa.restores.delete',
        'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => ProcedureRestoresRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

EventBus::on('audio_reports.calendar.cell', static function ($payload) {
    return CalendarOverlay::onCell($payload);
});

// Unique bracelet scans matched to openings (window after collection) + SCORE_RATE on collect.
EventBus::on('audio_pipeline.collect.after_admin', [TermScanCollect::class, 'onCollectAfterAdmin']);

EventBus::on('audio_reports.day_quality.part_metric', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $cond = (string)($payload['cond_type'] ?? '');
    if ($cond !== 'term_scan_unique' && $cond !== 'term_scan_conversion') {
        return $payload;
    }
    if (!TermScansRepository::tableReady() || !LikespaConfig::flag('term_scans_enabled', true)) {
        return $payload;
    }
    $adminId = (int)($payload['admin_id'] ?? 0);
    $date = (string)($payload['date'] ?? '');
    $scriptId = (int)($payload['script_id'] ?? 0);
    if ($adminId < 1 || $date === '' || $scriptId < 1) {
        return $payload;
    }
    $m = TermScanCollect::matchedUniqueForScript($adminId, $date, $scriptId);
    if (empty($m['available'])) {
        return $payload;
    }
    $unique = (int)($m['unique_clients'] ?? 0);
    $payload['available'] = true;
    $payload['numerator'] = $unique;
    $payload['denominator'] = (int)($m['matched_sessions'] ?? 0);
    // Gate thresholds compare unique matched clients (not a percent).
    $payload['percent'] = (float)$unique;
    $payload['window_sec'] = (int)($m['window_sec'] ?? 0);
    return $payload;
});

EventBus::on('procedures.list.row', static function ($payload) {
    return ProcedureFloorLinks::onListRow($payload);
});

EventBus::on('sites.cart.booking', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    return FreeTicket::onCartBooking($payload);
});

EventBus::on('sites.diagnose', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    return FreeTicket::onDiagnose($payload);
});

EventBus::on('sites.host_edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    return FreeTicket::onHostEditSections($payload);
});

EventBus::on('sites.host_edit.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    return FreeTicket::onHostEditSave($payload);
});

EventBus::on('booking.book.before', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    return FreeTicket::onBookBefore($payload);
});

Health::register('likespa.free_ticket', 'likespa', static function (): array {
    $th = FreeTicket::threshold();
    $hostsWith = 0;
    if (class_exists(SiteHostsRepository::class, false)
        && SiteHostsRepository::tableReady()
        && Database::columnExists('base_site_hosts', 'free_ticket')
    ) {
        foreach (SiteHostsRepository::list(['limit' => 200])['items'] as $h) {
            if (!empty($h['free_ticket'])) {
                $hostsWith++;
            }
        }
    }
    $meta = [
        'threshold' => $th,
        'hosts_with_flag' => $hostsWith,
        'diagnose' => '/sites/status?format=json',
    ];
    if ($th < 1) {
        return ['status' => 'ok', 'message' => 'FREE_TICKET off', 'meta' => $meta];
    }
    if ($hostsWith < 1) {
        return [
            'status' => 'degraded',
            'message' => 'threshold set but no host free_ticket=1',
            'meta' => $meta,
        ];
    }
    return ['status' => 'ok', 'message' => 'FREE_TICKET ready', 'meta' => $meta];
}, 'FREE_TICKET threshold / hosts');

EventBus::on('core.user_edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $user = $payload['user'] ?? null;
    if (!is_array($user)) {
        return $payload;
    }
    ob_start();
    require __DIR__ . '/views/_user_edit_site.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('core.user_edit.save', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if (array_key_exists('link_ok', $post)) {
        $data['link_ok'] = trim((string)$post['link_ok']);
    }
    if (array_key_exists('photo', $post)) {
        $data['photo'] = trim((string)$post['photo']);
    }
    if (array_key_exists('site_descr', $post)) {
        $data['site_descr'] = trim((string)$post['site_descr']);
    }
    $payload['data'] = $data;
    return $payload;
});

EventBus::on('core.user_edit.profile', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $user = $payload['user'] ?? null;
    if (!is_array($user)) {
        return $payload;
    }
    ob_start();
    require __DIR__ . '/views/_user_profile_site.php';
    $payload['html_site'] = ($payload['html_site'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('calendar.settings.sections', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $payload['html'] = (string)($payload['html'] ?? '') . View::capture('_calendar_slot_settings', [
        'intervalApi' => LikespaConfig::slotIntervalMinApi(),
        'intervalTermy' => LikespaConfig::slotIntervalMinTermy(),
        'termyLookaheadDays' => LikespaConfig::termyLookaheadDays(),
        'termyUntilDate' => LikespaConfig::termyUntilDate(),
        'termyBlockedDatesText' => implode("\n", LikespaConfig::termyBlockedDates()),
    ], 'likespa');
    return $payload;
});

EventBus::on('calendar.settings.save', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if (!isset($post['likespa_slot_settings_save'])) {
        return $payload;
    }
    LikespaConfig::saveSlotIntervalsFromPost($post);
    LikespaConfig::saveTermyHorizonFromPost($post);
    return $payload;
});

// Remittance expected revenue for spa ops (calendar day footer formula).
EventBus::on('remittances.day_expected', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    if (!class_exists('ProceduresRepository', false) || !ModuleManager::isEnabled('procedures')) {
        return $payload;
    }
    $ymd = trim((string)($payload['date_ymd'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
        return $payload;
    }
    $filter = is_array($payload['channels_filter'] ?? null) ? $payload['channels_filter'] : [];
    if ($filter !== [] && !in_array('spa_ops', $filter, true)) {
        return $payload;
    }
    $dayStart = strtotime($ymd . ' 00:00:00');
    if ($dayStart === false) {
        return $payload;
    }
    $stats = ProceduresRepository::dayColumnStats($dayStart, $dayStart + 86400, null);
    $amount = round((float)($stats['revenue'] ?? 0), 2);
    if (!isset($payload['channels']) || !is_array($payload['channels'])) {
        $payload['channels'] = [];
    }
    $payload['channels'][] = [
        'code' => 'spa_ops',
        'amount' => $amount,
        'source' => 'procedures',
    ];
    $payload['amount'] = round((float)($payload['amount'] ?? 0) + $amount, 2);
    return $payload;
});
