<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/CalendarConfig.php';
require_once __DIR__ . '/lib/CalendarMeetings.php';
require_once __DIR__ . '/lib/EventItemsRepository.php';
require_once __DIR__ . '/lib/EventsRepository.php';
require_once __DIR__ . '/lib/CalendarViewScope.php';
require_once __DIR__ . '/lib/CalendarWeek.php';
require_once __DIR__ . '/lib/CalendarTimeline.php';
require_once __DIR__ . '/lib/CalendarWidgets.php';
require_once __DIR__ . '/lib/CalendarDayStats.php';
require_once __DIR__ . '/lib/CalendarTimelineEnrich.php';
require_once __DIR__ . '/lib/CalendarViewPref.php';
require_once __DIR__ . '/lib/CalendarRail.php';
require_once __DIR__ . '/lib/CalendarEventActions.php';
require_once __DIR__ . '/lib/CalendarAssistantPreview.php';
require_once __DIR__ . '/lib/CalendarAssistantPreflight.php';
require_once __DIR__ . '/lib/CalendarBiContrib.php';
require_once __DIR__ . '/lib/CalendarPurgeTargets.php';
require_once __DIR__ . '/lib/CalendarNotifyProvider.php';
CalendarNotifyProvider::register();

EventBus::on('import.pseudo.purge.targets', [CalendarPurgeTargets::class, 'onTargets']);
EventBus::on('bi.datasets', [CalendarBiContrib::class, 'onDatasets']);
EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'calendar.day',
        'module' => 'calendar',
        'permission' => 'calendar.view',
        'path' => '/calendar/day/{date}',
        'label' => 'calendar.menu.week',
        'params' => [
            'date' => ['type' => 'date', 'required' => true],
            'staff' => ['type' => 'int'],
            'branch' => ['type' => 'int'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return CalendarAssistantPreview::onWritePreview($payload);
});

EventBus::on('assistant.write.preflight', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return CalendarAssistantPreflight::onWritePreflight($payload);
});

EventBus::on('assistant.system.hints', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $ids = is_array($payload['op_ids'] ?? null) ? $payload['op_ids'] : [];
    $hints = is_array($payload['hints'] ?? null) ? $payload['hints'] : [];
    if (isset($ids['calendar.events.create']) || isset($ids['calendar.day'])) {
        $hints[] = t('calendar.assistant.hint_block');
    }
    $payload['hints'] = $hints;
    return $payload;
});

EventBus::on('core.layout.gate', [CalendarRail::class, 'onGate']);
EventBus::on('core.layout.rail', [CalendarRail::class, 'onRail']);
EventBus::on('core.dashboard.rail_options', [CalendarRail::class, 'onOptions']);
EventBus::on('core.dashboard.rail_options_save', [CalendarRail::class, 'onOptionsSave']);

Assets::register('calendar', [
    'css' => ['calendar.css'],
    'js' => ['phone-ru.js', 'calendar.js'],
]);
ModuleManager::registerMenuGroup('calendar.menu.group', 200, '/calendar', '📅');

StatusesRepository::registerFieldGroup([
    'title' => 'calendar.statuses.group',
    'when' => 'calendar',
    'fields' => [
        ['key' => 'EVT_MY_ONLY', 'label' => 'calendar.statuses.field.EVT_MY_ONLY', 'type' => 'checkbox'],
        ['key' => 'EVT_OLD', 'label' => 'calendar.statuses.field.EVT_OLD', 'type' => 'checkbox'],
        ['key' => 'EVT_MONEY_DATA', 'label' => 'calendar.statuses.field.EVT_MONEY_DATA', 'type' => 'checkbox'],
        ['key' => 'EVT_DELETE', 'label' => 'calendar.statuses.field.EVT_DELETE', 'type' => 'checkbox'],
        ['key' => 'EVT_CREATE_NEW', 'label' => 'calendar.statuses.field.EVT_CREATE_NEW', 'type' => 'checkbox'],
        ['key' => 'EVT_MODIFY', 'label' => 'calendar.statuses.field.EVT_MODIFY', 'type' => 'checkbox'],
        ['key' => 'EVT_BONUS', 'label' => 'calendar.statuses.field.EVT_BONUS', 'type' => 'checkbox'],
        ['key' => 'EVT_CONTACT_DATA', 'label' => 'calendar.statuses.field.EVT_CONTACT_DATA', 'type' => 'checkbox'],
        ['key' => 'EVT_DOC_LINKS', 'label' => 'calendar.statuses.field.EVT_DOC_LINKS', 'type' => 'checkbox'],
        ['key' => 'EVT_PHOTOS', 'label' => 'calendar.statuses.field.EVT_PHOTOS', 'type' => 'checkbox'],
    ],
]);

$pages = [
    '/calendar' => ['permission' => 'calendar.view', 'methods' => ['GET', 'POST'], 'file' => 'week.php'],
    '/calendar/week/{date}' => ['permission' => 'calendar.view', 'methods' => ['GET', 'POST'], 'file' => 'week.php'],
    '/calendar/day/{date}' => ['permission' => 'calendar.view', 'methods' => ['GET', 'POST'], 'file' => 'day.php'],
    '/calendar/events' => ['permission' => 'calendar.view', 'methods' => ['GET'], 'file' => 'events_list.php'],
    '/calendar/events/new' => ['permission' => 'calendar.edit', 'methods' => ['GET', 'POST'], 'file' => 'event_edit.php'],
    '/calendar/events/{id}/edit' => ['permission' => 'calendar.edit', 'methods' => ['GET', 'POST'], 'file' => 'event_edit.php'],
    '/calendar/clients' => ['permission' => 'calendar.edit', 'methods' => ['GET'], 'file' => 'clients.php'],
    '/calendar/products' => ['permission' => 'calendar.edit', 'methods' => ['GET'], 'file' => 'products.php'],
    '/calendar/nazop' => ['permission' => 'calendar.view', 'methods' => ['GET', 'POST'], 'file' => 'nazop.php'],
    '/calendar/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    '/calendar/minical' => ['permission' => 'calendar.view', 'methods' => ['GET'], 'file' => 'minical.php'],
    '/calendar/meetings' => ['permission' => 'calendar.view', 'methods' => ['GET', 'POST'], 'file' => 'meetings.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'calendar',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/calendar/pages/' . $file);
        },
    ];
    $perm = (string)($def['permission'] ?? '');
    if ($perm !== '') {
        $route['permission'] = $perm;
    }
    $capability = (string)($def['capability'] ?? '');
    if ($capability !== '') {
        $route['capability'] = $capability;
    }
    ModuleManager::registerRoute($path, $route);
}

EventBus::on('core.dashboard.catalog', static function ($catalog) {
    if (!is_array($catalog)) {
        $catalog = [];
    }
    if (!Auth::can('calendar.view') || !Database::tableExists('base_events')) {
        return $catalog;
    }
    $catalog[] = [
        'id' => 'calendar.upcoming',
        'title' => t('calendar.widget.upcoming.title'),
        'module' => 'calendar',
        'default_order' => 10,
        'default_on' => true,
        'settings' => DashboardWidgets::limitSettingSchema(8, 1, 40),
    ];
    $catalog[] = [
        'id' => 'calendar.today_board',
        'title' => t('calendar.widget.board.title'),
        'module' => 'calendar',
        'default_order' => 11,
        'default_on' => false,
        'settings' => [],
    ];
    return $catalog;
});

EventBus::on('core.dashboard.widgets', static function ($widgets) {
    if (!is_array($widgets)) {
        $widgets = [];
    }
    if (!Auth::can('calendar.view') || !Database::tableExists('base_events')) {
        return $widgets;
    }

    $staffId = CalendarWidgets::staffFilter();
    $myOnly = CalendarWidgets::myOnly();
    $staffForLinks = $myOnly ? Auth::userId() : 0;
    $now = DemoMode::now();
    $dayHref = EventsRepository::dayUrl($now, $staffForLinks);
    $weekHref = EventsRepository::weekUrl($now, $staffForLinks);

    if (DashboardWidgets::isEnabled('calendar.upcoming')) {
        $limit = (int)DashboardWidgets::setting('calendar.upcoming', 'limit', 8);
        if ($limit < 1) {
            $limit = 8;
        }
        $items = CalendarWidgets::todayFeed($staffId, $limit);
        $html = View::capture('_widget_upcoming', [
            'items' => $items,
            'myOnly' => $myOnly,
        ], 'calendar');
        $widgets[] = [
            'id' => 'calendar.upcoming',
            'title' => t('calendar.widget.upcoming.title'),
            'html' => $html,
            'tone' => $items ? 'ok' : 'neutral',
            'href' => $weekHref,
            'href_mobile' => $dayHref,
            'size' => 'lg',
        ];
    }

    if (DashboardWidgets::isEnabled('calendar.today_board')) {
        Assets::need('calendar');
        $dayStart = DemoMode::dayStart();
        $dayEnd = $dayStart + 86400;
        $events = CalendarWidgets::eventsTodayActive($staffId, false);
        // Board also shows earlier-today finished? User asked ongoing + future — use active filter.
        // But board visual of "today" might want all of today's remaining; already have that.
        $procedures = CalendarWidgets::canSeeProcedures()
            ? CalendarWidgets::proceduresTodayActive($staffId)
            : [];
        $orders = [];
        if (class_exists('OrdersRepository', false) && Database::tableExists('base_orders')) {
            $allow = array_fill_keys(OrdersRepository::NEW_STATUSES, true);
            $orders = OrdersRepository::listForDayRange($dayStart - 1, $dayEnd, $staffId);
            $orders = array_values(array_filter($orders, static function (array $o) use ($now, $allow): bool {
                $st = (string)($o['status'] ?? '');
                return isset($allow[$st]) && (int)($o['dt_event'] ?? 0) >= $now - 1800;
            }));
        }
        $chips = CalendarTimeline::chipsForBoard($dayStart, $events, $procedures, $orders);
        $html = View::capture('_widget_today_board', [
            'hours' => CalendarTimeline::hours(),
            'gridHeight' => CalendarTimeline::gridHeight(),
            'pxPerHour' => CalendarTimeline::PX_PER_HOUR,
            'chips' => $chips,
            'myOnly' => $myOnly,
        ], 'calendar');
        $widgets[] = [
            'id' => 'calendar.today_board',
            'title' => t('calendar.widget.board.title'),
            'html' => $html,
            'tone' => $chips ? 'ok' : 'neutral',
            'href' => $weekHref,
            'href_mobile' => $dayHref,
            'size' => 'lg',
        ];
    }

    return $widgets;
});

BulkActions::register('calendar_events', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'calendar.delete',
    'confirm' => 'calendar.event.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        $id = (int)($ids[0] ?? 0);
        $redirect = '/calendar';
        if ($id > 0) {
            $row = EventsRepository::find($id);
            if ($row !== null) {
                $redirect = EventsRepository::weekUrl((int)($row['dtstart'] ?? 0));
            }
        }
        $done = EventsRepository::deleteByIds($ids);
        return ['done' => $done, 'skipped' => [], 'redirect' => $redirect];
    },
]);

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (($payload['list_id'] ?? '') !== 'calendar_events' || ($payload['action'] ?? '') !== 'delete') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    $row = $id > 0 ? EventsRepository::find($id) : null;
    if ($row === null || !EventsRepository::canDelete($row)) {
        $payload['blocked'] = true;
        $payload['reason'] = t('calendar.event.err.no_delete');
    }
    return $payload;
});

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (!empty($payload['blocked'])) {
        return $payload;
    }
    if ((string)($payload['list_id'] ?? '') !== 'core_users' || (string)($payload['action'] ?? '') !== 'delete') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($id < 1 || !Database::tableExists('base_events') || !Database::columnExists('base_events', 'ID_OPERATOR')) {
        return $payload;
    }
    $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_events WHERE ID_OPERATOR = ?');
    $st->execute([$id]);
    $n = (int)$st->fetchColumn();
    if ($n > 0) {
        $payload['blocked'] = true;
        $payload['reason'] = t('calendar.users.err.in_use', ['n' => $n]);
    }
    return $payload;
});

Health::register('calendar.hours', 'calendar', static function (): array {
    $start = (int)Config::get('calendar', 'hour_start', 9);
    $end = (int)Config::get('calendar', 'hour_end', 21);
    if ($start < 0 || $start > 23 || $end < 1 || $end > 24 || $start >= $end) {
        return [
            'status' => 'fail',
            'message' => "invalid calendar hours hour_start={$start} hour_end={$end}",
            'meta' => ['hour_start' => $start, 'hour_end' => $end],
        ];
    }
    return [
        'status' => 'ok',
        'message' => "hours {$start}–{$end}",
        'meta' => ['hour_start' => $start, 'hour_end' => $end],
    ];
}, 'Calendar day hours');

EventBus::on('projects.link_types.collect', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $payload['types'][] = [
        'type' => 'calendar_event',
        'label' => t('projects.links.type.calendar_event'),
        'module' => 'calendar',
        'permission' => 'calendar.view',
        'resolve' => static function (array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Database::pdo()->prepare("SELECT ID, DTSTART, CONTENT, DESCR FROM base_events WHERE ID IN ({$in})");
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $dt = (int)($r['DTSTART'] ?? 0) > 0 ? date('d.m.Y H:i', (int)$r['DTSTART']) : '';
                $title = trim((string)($r['CONTENT'] ?? ''));
                if ($title === '') {
                    $title = trim((string)($r['DESCR'] ?? ''));
                }
                if ($title === '') {
                    $title = '#' . $id;
                }
                $out[$id] = [
                    'title' => mb_substr($title, 0, 120),
                    'subtitle' => $dt,
                    'url' => '/calendar/events/' . $id . '/edit',
                    'badge' => '',
                ];
            }
            return $out;
        },
        'search' => static function (string $q, int $limit): array {
            $pdo = Database::pdo();
            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = $pdo->prepare('SELECT ID, DTSTART, CONTENT, DESCR FROM base_events WHERE CONTENT LIKE ? OR DESCR LIKE ? ORDER BY DTSTART DESC, ID DESC LIMIT ' . (int)$limit);
                $stmt->execute([$like, $like]);
            } else {
                $stmt = $pdo->query('SELECT ID, DTSTART, CONTENT, DESCR FROM base_events ORDER BY DTSTART DESC, ID DESC LIMIT ' . (int)$limit);
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $dt = (int)($r['DTSTART'] ?? 0) > 0 ? date('d.m.Y H:i', (int)$r['DTSTART']) : '';
                $title = trim((string)($r['CONTENT'] ?? ''));
                if ($title === '') {
                    $title = trim((string)($r['DESCR'] ?? ''));
                }
                $out[] = [
                    'id' => $id,
                    'title' => $title !== '' ? mb_substr($title, 0, 120) : ('#' . $id),
                    'subtitle' => $dt,
                ];
            }
            return $out;
        },
    ];
    return $payload;
});

EventBus::on('core.entity_link', static function ($p) {
    if (!is_array($p) || !empty($p['path'])) {
        return $p;
    }
    $id = (int)($p['entity_id'] ?? 0);
    if ($id > 0 && ($p['module'] ?? '') === 'calendar' && ($p['entity'] ?? '') === 'event') {
        $p['path'] = '/calendar/events/' . $id . '/edit';
    }
    return $p;
});

EventBus::on('calendar.event.saved', static function ($p) {
    if (!is_array($p)) {
        return $p;
    }
    $id = (int)($p['id'] ?? 0);
    if ($id > 0) {
        EventBus::emit('activity.record', [
            'module' => 'calendar',
            'entity' => 'event',
            'op' => !empty($p['is_new']) ? 'create' : 'update',
            'entity_id' => $id,
        ]);
    }
    $data = is_array($p['data'] ?? null) ? $p['data'] : [];
    $cid = (int)($data['id_user'] ?? $data['client_id'] ?? $data['ID_USER'] ?? 0);
    if ($cid > 0) {
        EventBus::emit('activity.record', [
            'module' => 'clients',
            'entity' => 'client',
            'op' => 'view',
            'entity_id' => $cid,
        ]);
    }
    return $p;
});
EventBus::on('activity.list_target', static function ($p) {
    if (!is_array($p) || (($p['module'] ?? '') !== '' && ($p['entity'] ?? '') !== '')) {
        return $p;
    }
    if ((string)($p['list_id'] ?? '') === 'calendar_events') {
        $p['module'] = 'calendar';
        $p['entity'] = 'event';
    }
    return $p;
});
