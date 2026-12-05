<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/VacationsRepository.php';
require_once __DIR__ . '/lib/VacationsConfig.php';
require_once __DIR__ . '/lib/VacationsNotifyProvider.php';
require_once __DIR__ . '/lib/VacationsGroupNotify.php';
require_once __DIR__ . '/lib/VacationsBiContrib.php';
require_once __DIR__ . '/lib/VacationsWizard.php';

VacationsNotifyProvider::register();

EventBus::on('bi.datasets', [VacationsBiContrib::class, 'onDatasets']);
EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'vacations.list',
        'module' => 'vacations',
        'permission' => 'vacations.view',
        'path' => '/vacations',
        'label' => 'vacations.menu.list',
        'params' => [
            'user_id' => ['type' => 'int'],
            'year' => ['type' => 'int'],
            'month' => ['type' => 'int'],
            'sign' => ['type' => 'int'],
            'id_type' => ['type' => 'int'],
            'direction' => ['type' => 'int'],
            'q' => ['type' => 'string'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

Cron::register('vacations.upcoming_remind', [
    'module' => 'vacations',
    'label' => 'vacations.cron.upcoming_remind',
    'daily_at' => VacationsConfig::remindDailyAt(),
    'handler' => static function (): array {
        return VacationsGroupNotify::cronRun();
    },
]);

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $opId = (string)($payload['op_id'] ?? '');
    if ($opId !== 'vacations.update' && $opId !== 'vacations.create') {
        return $payload;
    }
    $args = is_array($payload['args'] ?? null) ? $payload['args'] : [];
    $row = $opId === 'vacations.update' ? VacationsRepository::find((int)($args['id'] ?? 0)) : null;
    $fmt = static function ($raw): string {
        $raw = trim((string)$raw);
        if ($raw === '') {
            return '';
        }
        $ts = ctype_digit($raw) ? (int)$raw : strtotime($raw);
        return $ts ? date('d.m.Y', $ts) : $raw;
    };
    $userId = (int)($args['user_id'] ?? ($row['user_id'] ?? 0));
    $lines = is_array($payload['lines'] ?? null) ? $payload['lines'] : [];
    if ($userId > 0) {
        $lines[] = t('vacations.assistant.preview.user', ['v' => UsersRepository::nameById($userId)]);
    }
    $newStart = $fmt($args['dt_start'] ?? ($row['dt_start'] ?? ''));
    $newEnd = $fmt($args['dt_end'] ?? ($row['dt_end'] ?? ''));
    if ($row !== null) {
        $lines[] = t('vacations.assistant.preview.was', [
            'v' => $fmt($row['dt_start']) . ' – ' . $fmt($row['dt_end']),
        ]);
    }
    if ($newStart !== '' || $newEnd !== '') {
        $lines[] = t('vacations.assistant.preview.will', ['v' => $newStart . ' – ' . $newEnd]);
    }
    $payload['lines'] = $lines;
    $payload['handled'] = true;
    return $payload;
});

Assets::register('vacations', [
    'css' => ['vacations.css'],
    'js' => ['vacations.js'],
]);

$pages = [
    '/vacations' => ['permission' => 'vacations.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/vacations/book' => ['permission' => 'vacations.view', 'methods' => ['GET', 'POST'], 'file' => 'book.php'],
    '/vacations/{id}/withdraw' => ['permission' => 'vacations.view', 'methods' => ['POST'], 'file' => 'withdraw.php'],
    '/vacations/{id}/sign' => ['permission' => 'vacations.view', 'methods' => ['POST'], 'file' => 'sign.php'],
    '/vacations/new' => ['permission' => 'vacations.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/vacations/{id}/edit' => ['permission' => 'vacations.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/vacations/settings' => [
        'permission' => 'vacations.edit',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'vacations',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/vacations/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = (string)$def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

BulkActions::register('vacations', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'vacations.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => VacationsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

BulkActions::register('vacations', 'sign', [
    'label' => 'vacations.bulk.sign',
    'permission' => 'vacations.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => VacationsRepository::signByIds($ids), 'skipped' => []];
    },
]);

// Calendar day footer: who is on paid leave that day (oper "О: …").
EventBus::on('calendar.day.stats', static function ($payload) {
    if (!is_array($payload) || !Auth::check() || !Database::tableExists('base_vacations')) {
        return $payload;
    }
    $days = is_array($payload['days'] ?? null) ? $payload['days'] : [];
    if ($days === []) {
        return $payload;
    }
    $ctx = is_array($payload['context'] ?? null) ? $payload['context'] : [];
    $myOnly = !empty($ctx['my_only']);
    $manager = VacationsRepository::canSeeOthers();
    $minTs = 0;
    $maxTs = 0;
    foreach ($days as $day) {
        if (!is_array($day) || (int)($day['ts_start'] ?? 0) < 1) {
            continue;
        }
        $minTs = $minTs === 0 ? (int)$day['ts_start'] : min($minTs, (int)$day['ts_start']);
        $maxTs = max($maxTs, (int)($day['ts_end'] ?? $day['ts_start'] + 86400));
    }
    if ($minTs < 1) {
        return $payload;
    }
    $rows = VacationsRepository::onLeaveBetween($minTs, $maxTs, $myOnly ? Auth::userId() : null, $manager);
    if ($rows === []) {
        return $payload;
    }
    foreach ($days as $date => $day) {
        if (!is_array($day)) {
            continue;
        }
        $from = (int)($day['ts_start'] ?? 0);
        $to = (int)($day['ts_end'] ?? 0);
        if ($from < 1 || $to <= $from) {
            continue;
        }
        $staffFilter = isset($day['staff_filter']) ? (int)$day['staff_filter'] : 0;
        $ids = [];
        foreach ($rows as $r) {
            if ($r['dt_start'] < $to && $r['dt_end'] >= $from
                && ($staffFilter < 1 || $r['user_id'] === $staffFilter)
                && !in_array($r['user_id'], $ids, true)
            ) {
                $ids[] = $r['user_id'];
            }
        }
        if ($ids === []) {
            continue;
        }
        $sections = is_array($day['sections'] ?? null) ? $day['sections'] : [];
        $sections[] = [
            'id' => 'vacations.on_leave',
            'module' => 'vacations',
            'order' => 45,
            'html' => View::capture('_day_stats_leave', [
                'names' => UsersRepository::acronymsList($ids),
            ], 'vacations'),
            'data' => ['user_ids' => $ids],
        ];
        $day['sections'] = $sections;
        $payload['days'][$date] = $day;
    }
    return $payload;
});

EventBus::on('core.notices.collect', static function ($notices) {
    if (!is_array($notices)) {
        $notices = [];
    }
    if (!Auth::check()) {
        return $notices;
    }
    foreach (VacationsRepository::noticesForUser(Auth::userId()) as $n) {
        $notices[] = $n;
    }
    return $notices;
});
