<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/ClientsRepository.php';
require_once __DIR__ . '/lib/ClientChannelsRepository.php';
require_once __DIR__ . '/lib/ClientIdentity.php';
require_once __DIR__ . '/lib/ClientContext.php';
require_once __DIR__ . '/lib/ClientStatusesRepository.php';
require_once __DIR__ . '/lib/ClientTagsRepository.php';
require_once __DIR__ . '/lib/ClientBotPlugin.php';
require_once __DIR__ . '/lib/ClientsAssistantPreview.php';
require_once __DIR__ . '/lib/ClientEmailVerification.php';
require_once __DIR__ . '/lib/ClientUnverifiedCleanup.php';
require_once __DIR__ . '/lib/ClientsPurgeTargets.php';

EventBus::on('import.pseudo.purge.targets', [ClientsPurgeTargets::class, 'onTargets']);
EventBus::on('bi.link_targets', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $targets = is_array($payload['targets'] ?? null) ? $payload['targets'] : [];
    $targets[] = [
        'id' => 'clients.list',
        'module' => 'clients',
        'permission' => 'clients.view',
        'path' => '/clients',
        'label' => 'clients.menu.base',
        'params' => [
            'q' => ['type' => 'string'],
            'enabled' => ['type' => 'enum', 'enum' => ['', '0', '1']],
            'status_id' => ['type' => 'int'],
            'tag_id' => ['type' => 'int'],
        ],
    ];
    $payload['targets'] = $targets;
    return $payload;
});

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return ClientsAssistantPreview::onWritePreview($payload);
});

ClientUnverifiedCleanup::register();

ModuleManager::registerMenuGroup('clients.menu.group', 400, '/clients', '👤');

StatusesRepository::registerFieldGroup([
    'title' => 'clients.statuses.group',
    'when' => 'clients',
    'fields' => [
        ['key' => 'CLIENT_BASE', 'label' => 'clients.statuses.field.CLIENT_BASE', 'type' => 'checkbox'],
        ['key' => 'CLIENTS_CRM_ACCESS', 'label' => 'clients.statuses.field.CLIENTS_CRM_ACCESS', 'type' => 'checkbox'],
    ],
]);
$pages = [
    '/clients' => ['permission' => 'clients.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/clients/new' => ['permission' => 'clients.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/clients/{id}' => ['permission' => 'clients.view', 'methods' => ['GET'], 'file' => 'view.php'],
    '/clients/{id}/edit' => ['permission' => 'clients.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/clients/{id}/verify-email' => ['permission' => 'clients.edit', 'methods' => ['POST'], 'file' => 'verify_email.php'],
    '/client-statuses' => ['permission' => 'clients.statuses', 'methods' => ['GET'], 'file' => 'statuses.php'],
    '/client-statuses/new' => ['permission' => 'clients.statuses', 'methods' => ['GET', 'POST'], 'file' => 'status_edit.php'],
    '/client-statuses/{id}/edit' => ['permission' => 'clients.statuses', 'methods' => ['GET', 'POST'], 'file' => 'status_edit.php'],
    '/client-tags' => ['permission' => 'clients.tags', 'methods' => ['GET', 'POST'], 'file' => 'tags.php'],
    '/client-tags/new' => ['permission' => 'clients.tags', 'methods' => ['GET', 'POST'], 'file' => 'tag_edit.php'],
    '/client-tags/{id}/edit' => ['permission' => 'clients.tags', 'methods' => ['GET', 'POST'], 'file' => 'tag_edit.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'clients',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/clients/pages/' . $file);
        },
    ]);
}

BulkActions::register('clients', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'clients.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => ClientsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
BulkActions::register('clients', 'enable', [
    'label' => 'core.bulk.enable',
    'permission' => 'clients.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => ClientsRepository::setEnabledByIds($ids, true), 'skipped' => []];
    },
]);
BulkActions::register('clients', 'disable', [
    'label' => 'core.bulk.disable',
    'permission' => 'clients.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => ClientsRepository::setEnabledByIds($ids, false), 'skipped' => []];
    },
]);
BulkActions::register('clients', 'assign_tag', [
    'label' => 'clients.bulk.assign_tag',
    'permission' => 'clients.edit',
    'fields' => [
        [
            'name' => 'tag_id',
            'type' => 'select',
            'label' => 'clients.bulk.tag',
            'options' => static function (): array {
                return ClientTagsRepository::names(true);
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        $tagId = (int)($params['tag_id'] ?? 0);
        if ($tagId < 1) {
            $skipped = [];
            foreach ($ids as $id) {
                $skipped[] = ['id' => (int)$id, 'reason' => t('clients.bulk.err.tag_required')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        return ['done' => ClientsRepository::addTagToClients($ids, $tagId), 'skipped' => []];
    },
]);
BulkActions::register('clients', 'unassign_tag', [
    'label' => 'clients.bulk.unassign_tag',
    'permission' => 'clients.edit',
    'fields' => [
        [
            'name' => 'tag_id',
            'type' => 'select',
            'label' => 'clients.bulk.tag',
            'options' => static function (): array {
                return ClientTagsRepository::names(false);
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        $tagId = (int)($params['tag_id'] ?? 0);
        if ($tagId < 1) {
            $skipped = [];
            foreach ($ids as $id) {
                $skipped[] = ['id' => (int)$id, 'reason' => t('clients.bulk.err.tag_required')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        return ['done' => ClientsRepository::removeTagFromClients($ids, $tagId), 'skipped' => []];
    },
]);

BulkActions::register('client_tags', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'clients.tags.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => ClientTagsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
BulkActions::register('client_statuses', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'clients.statuses.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ClientStatusesRepository::deleteByIds($ids);
    },
]);
EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (($payload['list_id'] ?? '') !== 'client_statuses' || ($payload['action'] ?? '') !== 'delete') {
        return $payload;
    }
    $n = ClientStatusesRepository::clientCount((int)($payload['id'] ?? 0));
    if ($n > 0) {
        $payload['blocked'] = true;
        $payload['reason'] = t('clients.status.err.in_use', ['n' => $n]);
    }
    return $payload;
});

EventBus::on('core.dashboard.catalog', static function ($catalog) {
    if (!is_array($catalog)) {
        $catalog = [];
    }
    if (!Database::tableExists('base_clients')) {
        return $catalog;
    }
    $catalog[] = [
        'id' => 'clients.count',
        'title' => t('clients.widget.title'),
        'module' => 'clients',
        'default_order' => 80,
        'default_on' => false,
    ];
    return $catalog;
});

EventBus::on('core.dashboard.widgets', static function ($widgets) {
    if (!is_array($widgets)) {
        $widgets = [];
    }
    if (!Database::tableExists('base_clients') || !DashboardWidgets::isEnabled('clients.count')) {
        return $widgets;
    }
    $active = 0;
    try {
        $active = (int)Database::pdo()->query(
            'SELECT COUNT(*) FROM base_clients WHERE enabled = 1'
        )->fetchColumn();
    } catch (Throwable $e) {
        $active = 0;
    }
    $widgets[] = [
        'id' => 'clients.count',
        'title' => t('clients.widget.title'),
        'body' => t('clients.widget.body', ['n' => $active]),
        'tone' => 'ok',
        'href' => '/clients',
        'size' => 'sm',
    ];
    return $widgets;
});

ClientBotPlugin::register();

EventBus::on('projects.link_types.collect', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $payload['types'][] = [
        'type' => 'client',
        'label' => t('projects.links.type.client'),
        'module' => 'clients',
        'permission' => 'clients.view',
        'resolve' => static function (array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Database::pdo()->prepare("SELECT id, name, tel, mail FROM base_clients WHERE id IN ({$in})");
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['id'];
                $sub = array_filter([(string)($r['tel'] ?? ''), (string)($r['mail'] ?? '')]);
                $out[$id] = [
                    'title' => trim((string)($r['name'] ?? '')) !== '' ? (string)$r['name'] : ('#' . $id),
                    'subtitle' => implode(' · ', $sub),
                    'url' => '/clients/' . $id,
                    'badge' => '',
                ];
            }
            return $out;
        },
        'search' => static function (string $q, int $limit): array {
            $pdo = Database::pdo();
            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = $pdo->prepare('SELECT id, name, tel, mail FROM base_clients WHERE name LIKE ? OR tel LIKE ? OR mail LIKE ? ORDER BY id DESC LIMIT ' . (int)$limit);
                $stmt->execute([$like, $like, $like]);
            } else {
                $stmt = $pdo->query('SELECT id, name, tel, mail FROM base_clients ORDER BY id DESC LIMIT ' . (int)$limit);
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['id'];
                $sub = array_filter([(string)($r['tel'] ?? ''), (string)($r['mail'] ?? '')]);
                $out[] = [
                    'id' => $id,
                    'title' => trim((string)($r['name'] ?? '')) !== '' ? (string)$r['name'] : ('#' . $id),
                    'subtitle' => implode(' · ', $sub),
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
    if ($id > 0 && ($p['module'] ?? '') === 'clients' && ($p['entity'] ?? '') === 'client') {
        $p['path'] = '/clients/' . $id;
    }
    return $p;
});

EventBus::on('clients.created', static function ($p) {
    if (is_array($p)) {
        EventBus::emit('activity.record', [
            'module' => 'clients',
            'entity' => 'client',
            'op' => 'create',
            'entity_id' => (int)($p['id'] ?? 0),
        ]);
    }
    return $p;
});
EventBus::on('clients.updated', static function ($p) {
    if (is_array($p)) {
        EventBus::emit('activity.record', [
            'module' => 'clients',
            'entity' => 'client',
            'op' => 'update',
            'entity_id' => (int)($p['id'] ?? 0),
        ]);
    }
    return $p;
});
EventBus::on('activity.list_target', static function ($p) {
    if (!is_array($p) || (($p['module'] ?? '') !== '' && ($p['entity'] ?? '') !== '')) {
        return $p;
    }
    $list = (string)($p['list_id'] ?? '');
    $map = [
        'clients' => 'client',
        'client_tags' => 'tag',
        'client_statuses' => 'status',
    ];
    if (isset($map[$list])) {
        $p['module'] = 'clients';
        $p['entity'] = $map[$list];
    }
    return $p;
});
