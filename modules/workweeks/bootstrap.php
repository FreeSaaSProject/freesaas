<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/WorkweeksRepository.php';
require_once __DIR__ . '/lib/WorkweeksAssistantPreview.php';
require_once __DIR__ . '/lib/WorkweeksAssistantPreflight.php';
require_once __DIR__ . '/lib/NeededPeopleBotPlugin.php';
require_once __DIR__ . '/lib/ShiftsBotPlugin.php';
require_once __DIR__ . '/lib/WorkweeksBiShiftLanes.php';
require_once __DIR__ . '/lib/WorkweeksBiContrib.php';
require_once __DIR__ . '/lib/WorkweeksShiftHorizon.php';

WorkweeksShiftHorizon::register();

EventBus::on('bi.datasets', [WorkweeksBiContrib::class, 'onDatasets']);
EventBus::on('bi.derive_steps', [WorkweeksBiContrib::class, 'onDeriveSteps']);
EventBus::on('bi.recipes', [WorkweeksBiContrib::class, 'onRecipes']);
EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'workweeks.list',
        'module' => 'workweeks',
        'permission' => 'workweeks.view',
        'path' => '/workweeks',
        'label' => 'workweeks.menu.list',
        'params' => [
            'date_from' => ['type' => 'date'],
            'date_to' => ['type' => 'date'],
            'user_id' => ['type' => 'int'],
            'q' => ['type' => 'string'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return WorkweeksAssistantPreview::onWritePreview($payload);
});

EventBus::on('assistant.write.preflight', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return WorkweeksAssistantPreflight::onWritePreflight($payload);
});

EventBus::on('assistant.system.hints', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $ids = is_array($payload['op_ids'] ?? null) ? $payload['op_ids'] : [];
    $hints = is_array($payload['hints'] ?? null) ? $payload['hints'] : [];
    if (isset($ids['workweeks.day']) || isset($ids['workweeks.list'])) {
        $hints[] = t('workweeks.assistant.hint');
    }
    $payload['hints'] = $hints;
    return $payload;
});

Assets::register('workweeks', [
    'css' => ['workweeks.css'],
    'js' => ['workweeks.js'],
]);

EventBus::on('core.user_edit.sections', static function ($payload) {
    if (!is_array($payload) || !Database::columnExists('base_users', 'ASSIST_TEAM')) {
        return $payload;
    }
    $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
    $checked = !empty($user['ASSIST_TEAM']) ? ' checked' : '';
    $payload['html_access'] = (string)($payload['html_access'] ?? '')
        . '<label class="check"><input type="checkbox" name="ASSIST_TEAM" value="1"' . $checked . '> '
        . te('workweeks.user.assist_team') . '</label>';
    return $payload;
});

EventBus::on('core.user_edit.save', static function ($payload) {
    if (!is_array($payload) || !Database::columnExists('base_users', 'ASSIST_TEAM')) {
        return $payload;
    }
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $data['ASSIST_TEAM'] = !empty($post['ASSIST_TEAM']) ? 1 : 0;
    $payload['data'] = $data;
    return $payload;
});

EventBus::on('core.user_edit.profile', static function ($payload) {
    if (!is_array($payload) || empty($payload['can_see_sensitive'])
        || !Database::columnExists('base_users', 'ASSIST_TEAM')
    ) {
        return $payload;
    }
    $user = is_array($payload['user'] ?? null) ? $payload['user'] : [];
    $yes = !empty($user['ASSIST_TEAM']) ? te('core.common.yes') : te('core.common.no');
    $payload['html_flags'] = (string)($payload['html_flags'] ?? '')
        . '<dt>' . te('workweeks.user.assist_team') . '</dt><dd>' . $yes . '</dd>';
    return $payload;
});

StatusesRepository::registerFieldGroup([
    'title' => 'workweeks.statuses.group',
    'when' => 'workweeks',
    'fields' => [
        ['key' => 'SHOW_LOAD_LEVEL', 'label' => 'workweeks.statuses.field.SHOW_LOAD_LEVEL', 'type' => 'checkbox'],
        ['key' => 'SHOW_IN_LOADS', 'label' => 'workweeks.statuses.field.SHOW_IN_LOADS', 'type' => 'checkbox'],
        ['key' => 'CAN_BE_ASSIGNED', 'label' => 'workweeks.statuses.field.CAN_BE_ASSIGNED', 'type' => 'checkbox'],
        ['key' => 'CAN_BE_ASSIGNED_ASANY', 'label' => 'workweeks.statuses.field.CAN_BE_ASSIGNED_ASANY', 'type' => 'checkbox'],
        ['key' => 'EVT_ASSIGN', 'label' => 'workweeks.statuses.field.EVT_ASSIGN', 'type' => 'checkbox'],
        ['key' => 'EVT_ASSIGN_MY', 'label' => 'workweeks.statuses.field.EVT_ASSIGN_MY', 'type' => 'checkbox'],
        ['key' => 'DEFAULT_PRICE_COL', 'label' => 'workweeks.statuses.field.DEFAULT_PRICE_COL', 'type' => 'select_shift'],
    ],
]);

$pages = [
    '/workweeks' => ['permission' => 'workweeks.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/workweeks/new' => ['permission' => 'workweeks.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/workweeks/{id}/edit' => ['permission' => 'workweeks.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/workweeks/nazop' => ['permission' => 'workweeks.view', 'methods' => ['GET', 'POST'], 'file' => 'nazop.php'],
    '/workweeks/nazcab' => ['permission' => 'workweeks.view', 'methods' => ['GET', 'POST'], 'file' => 'nazcab.php'],
    '/workweeks/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
    // Legacy day URL → list filtered by date
    '/workweeks/day/{date}' => ['permission' => 'workweeks.view', 'methods' => ['GET'], 'file' => 'day_redirect.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'workweeks',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/workweeks/pages/' . $file);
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

BulkActions::register('workweeks', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'workweeks.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => WorkweeksRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (!empty($payload['blocked'])) {
        return $payload;
    }
    if ((string)($payload['list_id'] ?? '') !== 'core_users' || (string)($payload['action'] ?? '') !== 'delete') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($id < 1 || !Database::tableExists('base_workweeks') || !Database::columnExists('base_workweeks', 'ID_USER')) {
        return $payload;
    }
    $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_workweeks WHERE ID_USER = ?');
    $st->execute([$id]);
    $n = (int)$st->fetchColumn();
    if ($n > 0) {
        $payload['blocked'] = true;
        $payload['reason'] = t('workweeks.users.err.in_use', ['n' => $n]);
    }
    return $payload;
});

$registerWorkweeksBots = static function (): void {
    NeededPeopleBotPlugin::register();
    ShiftsBotPlugin::register();
};
if (ModuleManager::isEnabled('bots')) {
    $registerWorkweeksBots();
}
EventBus::on('bots.ready', static function ($payload) use ($registerWorkweeksBots) {
    $registerWorkweeksBots();
    return is_array($payload) ? $payload : [];
});
