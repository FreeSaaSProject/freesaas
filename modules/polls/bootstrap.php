<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/PollsRepository.php';
require_once __DIR__ . '/lib/PollScopesRepository.php';

if (class_exists('AppRuntime', false) && AppRuntime::isStorefront()) {
    return;
}

ModuleManager::registerMenuGroup('polls.menu.group', 900, '/polls', '🗳️');

$pages = [
    '/polls' => ['permission' => 'polls.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/polls/new' => ['permission' => 'polls.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/polls/{id}/edit' => ['permission' => 'polls.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/polls/create-brief' => ['permission' => 'polls.edit', 'methods' => ['POST'], 'file' => 'create_brief.php'],
    '/polls/settings' => [
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'polls',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/polls/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    if (!empty($def['permission'])) {
        $route['permission'] = $def['permission'];
    }
    ModuleManager::registerRoute($path, $route);
}

BulkActions::register('polls', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'polls.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => PollsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);

EventBus::on('projects.link_types.collect', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $payload['types'][] = [
        'type' => 'poll',
        'label' => t('projects.links.type.poll'),
        'module' => 'polls',
        'permission' => 'polls.view',
        'resolve' => static function (array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Database::pdo()->prepare("SELECT ID, NAME, ENABLED FROM base_polls WHERE ID IN ({$in})");
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $out[$id] = [
                    'title' => trim((string)($r['NAME'] ?? '')) !== '' ? (string)$r['NAME'] : ('#' . $id),
                    'subtitle' => '',
                    'url' => '/polls/' . $id . '/edit',
                    'badge' => '',
                ];
            }
            return $out;
        },
        'search' => static function (string $q, int $limit): array {
            $pdo = Database::pdo();
            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = $pdo->prepare('SELECT ID, NAME FROM base_polls WHERE PID = 0 AND NAME LIKE ? ORDER BY ID DESC LIMIT ' . (int)$limit);
                $stmt->execute([$like]);
            } else {
                $stmt = $pdo->query('SELECT ID, NAME FROM base_polls WHERE PID = 0 ORDER BY ID DESC LIMIT ' . (int)$limit);
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $out[] = [
                    'id' => $id,
                    'title' => trim((string)($r['NAME'] ?? '')) !== '' ? (string)$r['NAME'] : ('#' . $id),
                    'subtitle' => '',
                ];
            }
            return $out;
        },
    ];
    return $payload;
});
