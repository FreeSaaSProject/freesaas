<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/SocialConfig.php';
require_once __DIR__ . '/lib/SocialJournal.php';
require_once __DIR__ . '/lib/SocialPolicyRepository.php';
require_once __DIR__ . '/lib/SocialMaterialsRepository.php';
require_once __DIR__ . '/lib/SocialMaterialTagsRepository.php';
require_once __DIR__ . '/lib/SocialMaterialRelationsRepository.php';
require_once __DIR__ . '/lib/SocialSeriesRepository.php';
require_once __DIR__ . '/lib/SocialChannelsRepository.php';
require_once __DIR__ . '/lib/SocialHashtagsRepository.php';
require_once __DIR__ . '/lib/SocialAssetStore.php';
require_once __DIR__ . '/lib/SocialPostsRepository.php';
require_once __DIR__ . '/lib/SocialScheduleException.php';
require_once __DIR__ . '/lib/SocialOutboxRepository.php';
require_once __DIR__ . '/lib/Publishers/SocialPublishResult.php';
require_once __DIR__ . '/lib/Publishers/SocialPublisher.php';
require_once __DIR__ . '/lib/Publishers/SocialPreviewable.php';
require_once __DIR__ . '/lib/Publishers/SocialPublisherRegistry.php';
require_once __DIR__ . '/lib/Publishers/ManualPublisher.php';
require_once __DIR__ . '/lib/Publishers/TelegramPublisher.php';
require_once __DIR__ . '/lib/Publishers/MaxPublisher.php';
require_once __DIR__ . '/lib/Publishers/SitesPublisher.php';
require_once __DIR__ . '/lib/MetaGraphClient.php';
require_once __DIR__ . '/lib/Publishers/InstagramPublisher.php';
require_once __DIR__ . '/lib/Publishers/ThreadsPublisher.php';
require_once __DIR__ . '/lib/SocialPostForm.php';
require_once __DIR__ . '/lib/SocialTelegramHtml.php';
require_once __DIR__ . '/lib/SocialPreview.php';
require_once __DIR__ . '/lib/SocialPreviewTokens.php';
require_once __DIR__ . '/lib/SocialDrain.php';
require_once __DIR__ . '/lib/SocialWorkflow.php';
require_once __DIR__ . '/lib/SocialAgentOps.php';
require_once __DIR__ . '/lib/SocialFront.php';
require_once __DIR__ . '/lib/SocialBlogViews.php';

SocialPublisherRegistry::register(new ManualPublisher());
SocialPublisherRegistry::register(new TelegramPublisher());
SocialPublisherRegistry::register(new MaxPublisher());
SocialPublisherRegistry::register(new SitesPublisher());
SocialPublisherRegistry::register(new InstagramPublisher());
SocialPublisherRegistry::register(new ThreadsPublisher());

SocialAgentOps::register();

EventBus::on('sites.front.resolve', [SocialFront::class, 'onSitesFrontResolve']);
EventBus::on('sites.sitemap', [SocialFront::class, 'onSitemap']);
EventBus::on('sites.page.inject', [SocialFront::class, 'onPageInject']);

Assets::register('social', [
    'css' => ['social.css'],
]);

ModuleManager::registerMenuGroup('social.menu.group', 320, '/social/calendar', '📣');

if (ModuleManager::isEnabled('media') && class_exists('MediaOwners', false)) {
    MediaOwners::register('base_social_posts', [
        'kinds' => ['image', 'cover', 'gallery'],
        'visibility' => 'public',
        'allow_public' => true,
        'replace_kinds' => ['cover'],
        'upload_permission' => 'social.edit',
    ]);
    // Shared illustrations for locale twins (reuse one upload across RU/EN posts).
    MediaOwners::register('base_social_materials', [
        'kinds' => ['image', 'cover', 'gallery'],
        'visibility' => 'public',
        'allow_public' => true,
        'replace_kinds' => ['cover'],
        'upload_permission' => 'social.edit',
    ]);
    MediaOwners::register('base_social_assets', [
        'kinds' => ['poster', 'image'],
        'visibility' => 'public',
        'allow_public' => true,
        'replace_kinds' => ['poster'],
        'upload_permission' => 'social.edit',
    ]);
    EventBus::on('media.owner.acl', static function (array $payload): array {
        $table = (string)($payload['owner_table'] ?? '');
        if ($table === 'base_social_posts' || $table === 'base_social_materials' || $table === 'base_social_assets') {
            $payload['allowed'] = Auth::can('social.edit') || Auth::can('social.publish');
        }

        return $payload;
    });
}

EventBus::on('bots.purposes.collect', static function (array $payload): array {
    $purposes = is_array($payload['purposes'] ?? null) ? $payload['purposes'] : [];
    $purposes['social'] = [
        'label' => t('social.bots.purpose'),
    ];
    $payload['purposes'] = $purposes;

    return $payload;
});

BulkActions::register('social_backlog', 'set_status', [
    'label' => 'social.bulk.set_status',
    'permission' => 'social.edit',
    'fields' => [
        [
            'name' => 'status',
            'type' => 'select',
            'label' => 'social.material.field.status',
            'options' => static function (): array {
                $out = [];
                foreach (SocialMaterialsRepository::STATUSES as $st) {
                    $out[$st] = t('social.status.' . $st);
                }

                return $out;
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        $status = (string)($params['status'] ?? '');
        if (!in_array($status, SocialMaterialsRepository::STATUSES, true)) {
            return ['done' => 0, 'skipped' => array_map(
                static fn (int $id): array => ['id' => $id, 'reason' => t('social.bulk.err.status_required')],
                $ids
            )];
        }

        return ['done' => SocialMaterialsRepository::setStatusByIds($ids, $status), 'skipped' => []];
    },
]);
BulkActions::register('social_backlog', 'set_editorial', [
    'label' => 'social.bulk.set_editorial',
    'permission' => 'social.edit',
    'fields' => [
        [
            'name' => 'editorial_status',
            'type' => 'select',
            'label' => 'social.material.field.editorial_status',
            'options' => static function (): array {
                $out = [];
                foreach (SocialMaterialsRepository::EDITORIAL_STATUSES as $st) {
                    $out[$st] = t('social.editorial.' . $st);
                }

                return $out;
            },
        ],
        [
            'name' => 'editorial_reason',
            'type' => 'text',
            'label' => 'social.material.field.editorial_reason',
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        $editorial = (string)($params['editorial_status'] ?? '');
        if (!in_array($editorial, SocialMaterialsRepository::EDITORIAL_STATUSES, true)) {
            return ['done' => 0, 'skipped' => array_map(
                static fn (int $id): array => ['id' => $id, 'reason' => t('social.bulk.err.editorial_required')],
                $ids
            )];
        }

        return [
            'done' => SocialMaterialsRepository::setEditorialByIds(
                $ids,
                $editorial,
                (string)($params['editorial_reason'] ?? '')
            ),
            'skipped' => [],
        ];
    },
]);
BulkActions::register('social_backlog', 'archive', [
    'label' => 'social.bulk.archive',
    'permission' => 'social.edit',
    'run' => static function (array $ids, array $params): array {
        return ['done' => SocialMaterialsRepository::setStatusByIds($ids, 'archived'), 'skipped' => []];
    },
]);
BulkActions::register('social_backlog', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'social.edit',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => SocialMaterialsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (($payload['list_id'] ?? '') !== 'social_backlog' || ($payload['action'] ?? '') !== 'delete') {
        return $payload;
    }
    $n = SocialMaterialsRepository::postsCount((int)($payload['id'] ?? 0));
    if ($n > 0) {
        $payload['blocked'] = true;
        $payload['reason'] = t('social.bulk.err.has_posts', ['n' => (string)$n]);
    }

    return $payload;
});

$pages = [
    '/social' => ['permission' => 'social.view', 'methods' => ['GET'], 'file' => 'calendar.php'],
    '/social/calendar' => ['permission' => 'social.view', 'methods' => ['GET'], 'file' => 'calendar.php'],
    '/social/backlog' => ['permission' => 'social.view', 'methods' => ['GET', 'POST'], 'file' => 'backlog.php'],
    '/social/board' => ['permission' => 'social.view', 'methods' => ['GET', 'POST'], 'file' => 'board.php'],
    '/social/series' => ['permission' => 'social.view', 'methods' => ['GET', 'POST'], 'file' => 'series.php'],
    '/social/series/new' => ['permission' => 'social.edit', 'methods' => ['GET', 'POST'], 'file' => 'series_edit.php'],
    '/social/series/{id}/edit' => ['permission' => 'social.edit', 'methods' => ['GET', 'POST'], 'file' => 'series_edit.php'],
    '/social/materials/new' => ['permission' => 'social.edit', 'methods' => ['GET', 'POST'], 'file' => 'material_edit.php'],
    '/social/materials/{id}' => ['permission' => 'social.view', 'methods' => ['GET', 'POST'], 'file' => 'material_view.php'],
    '/social/materials/{id}/edit' => ['permission' => 'social.edit', 'methods' => ['GET', 'POST'], 'file' => 'material_edit.php'],
    '/social/posts/new' => ['permission' => 'social.edit', 'methods' => ['GET', 'POST'], 'file' => 'post_edit.php'],
    '/social/posts/{id}' => ['permission' => 'social.view', 'methods' => ['GET', 'POST'], 'file' => 'post_view.php'],
    '/social/posts/{id}/edit' => ['permission' => 'social.edit', 'methods' => ['GET', 'POST'], 'file' => 'post_edit.php'],
    '/social/posts/{id}/preview' => ['permission' => 'social.view', 'methods' => ['GET', 'POST'], 'file' => 'post_preview.php'],
    '/social/assets' => ['permission' => 'social.view', 'methods' => ['GET', 'POST'], 'file' => 'assets.php'],
    '/social/assets/{id}/file' => ['permission' => 'social.view', 'methods' => ['GET'], 'file' => 'asset_file.php'],
    '/social/hashtags' => ['permission' => 'social.edit', 'methods' => ['GET', 'POST'], 'file' => 'hashtags.php'],
    '/social/material-tags' => ['permission' => 'social.edit', 'methods' => ['GET', 'POST'], 'file' => 'material_tags.php'],
    '/social/channels' => ['permission' => 'social.manage', 'methods' => ['GET', 'POST'], 'file' => 'channels.php', 'capability' => 'SUPERADMIN_ACCESS'],
    '/social/channels/new' => ['permission' => 'social.manage', 'methods' => ['GET', 'POST'], 'file' => 'channel_edit.php', 'capability' => 'SUPERADMIN_ACCESS'],
    '/social/channels/{id}/edit' => ['permission' => 'social.manage', 'methods' => ['GET', 'POST'], 'file' => 'channel_edit.php', 'capability' => 'SUPERADMIN_ACCESS'],
    '/social/policy' => ['permission' => 'social.manage', 'methods' => ['GET', 'POST'], 'file' => 'policy.php', 'capability' => 'SUPERADMIN_ACCESS'],
    '/social/settings' => ['permission' => 'social.manage', 'methods' => ['GET', 'POST'], 'file' => 'settings.php', 'capability' => 'SUPERADMIN_ACCESS'],
    '/social/outbox' => ['permission' => 'social.publish', 'methods' => ['GET', 'POST'], 'file' => 'outbox.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'social',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/social/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

// Public share link of the read-only preview (token = access to exactly one post; see SocialPreviewTokens).
ModuleManager::registerRoute('/social/preview/{token}', [
    'module' => 'social',
    'methods' => ['GET'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/social/pages/preview_public.php');
    },
]);

Cron::register('social.outbox_tick', [
    'module' => 'social',
    'label' => 'social.cron.outbox_tick',
    'every' => 5,
    'handler' => static function (): array {
        $r = SocialDrain::run(20);

        return [
            'ok' => ((int)($r['errors'] ?? 0)) === 0,
            'processed' => (int)($r['processed'] ?? 0),
            'sent' => (int)($r['sent'] ?? 0),
            'skipped' => (int)($r['skipped'] ?? 0),
            'errors' => (int)($r['errors'] ?? 0),
            'message' => (string)($r['message'] ?? ''),
        ];
    },
]);
