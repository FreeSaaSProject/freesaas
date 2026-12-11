<?php
declare(strict_types=1);

require_once base_path('modules/polls/lib/PollsRepository.php');
require_once __DIR__ . '/lib/PollAnswersCodec.php';
require_once __DIR__ . '/lib/PollWalkEngine.php';
require_once __DIR__ . '/lib/PollInvitesConfig.php';
require_once __DIR__ . '/lib/PollInvitesRepository.php';
require_once __DIR__ . '/lib/PollInvitesLongJob.php';
require_once __DIR__ . '/lib/PollInvitesBiContrib.php';
require_once __DIR__ . '/lib/PollPublic.php';

Assets::register('poll_invites', [
    'css' => ['poll_invites.css'],
]);

// Respondent fill by personal link (no login). Long random codes only — see PollPublic.
// Registered on both admin and storefront so links work on public site domains (/q/{code}).
ModuleManager::registerRoute('/q/{code}', [
    'module' => 'poll_invites',
    'methods' => ['GET', 'POST'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/poll_invites/pages/public.php');
    },
]);

if (class_exists('AppRuntime', false) && AppRuntime::isStorefront()) {
    return;
}

LongJob::register(PollInvitesLongJob::TYPE_DELETE_UNFILLED, [
    'module' => 'poll_invites',
    'permission' => 'poll_invites.delete',
    'defaults' => ['tick_seconds' => 20, 'chunk' => PollInvitesLongJob::CHUNK],
    'contexts' => [
        'ui' => ['tick_seconds' => 20],
        'cli' => ['tick_seconds' => 60],
    ],
    'agent' => ['mode' => 'tick', 'assistant' => false],
    'on_start' => [PollInvitesLongJob::class, 'onStart'],
    'tick' => [PollInvitesLongJob::class, 'tick'],
]);

EventBus::on('bi.datasets', [PollInvitesBiContrib::class, 'onDatasets']);

$pages = [
    '/poll-invites' => ['permission' => 'poll_invites.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/poll-invites/longjob' => [
        'permission' => 'poll_invites.delete',
        'methods' => ['POST'],
        'file' => 'longjob.php',
    ],
    '/poll-invites/unviewed' => [
        'permission' => 'poll_invites.view',
        'methods' => ['GET', 'POST'],
        'file' => 'unviewed.php',
    ],
    '/poll-invites/new' => [
        'permission' => 'poll_invites.edit',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'edit.php',
    ],
    '/poll-invites/oral-asked' => [
        'permission' => 'poll_invites.edit',
        'methods' => ['POST'],
        'file' => 'oral_asked.php',
    ],
    '/poll-invites/{id}/edit' => [
        'permission' => 'poll_invites.edit',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'edit.php',
    ],
    '/poll-invites/{id}/fill' => [
        'permission' => 'poll_invites.edit',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'fill.php',
    ],
    '/poll-invites/{id}/refill' => [
        'permission' => 'poll_invites.edit',
        'methods' => ['POST'],
        'file' => 'refill.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'poll_invites',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/poll_invites/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

// Short card URL → edit form (scores + responsible staff).
ModuleManager::registerRoute('/poll-invites/{id}', [
    'module' => 'poll_invites',
    'methods' => ['GET'],
    'permission' => 'poll_invites.edit',
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        $id = (int)(Router::param('id') ?? 0);
        if ($id < 1) {
            redirect('/poll-invites');
            return;
        }
        redirect('/poll-invites/' . $id . '/edit');
    },
]);

BulkActions::register('poll_invites', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'poll_invites.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => PollInvitesRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
BulkActions::register('poll_invites', 'delete_unfilled', [
    'label' => 'poll_invites.bulk.delete_unfilled',
    'permission' => 'poll_invites.delete',
    'confirm' => 'poll_invites.bulk.confirm_delete_unfilled',
    'confirm_empty' => 'poll_invites.bulk.confirm_delete_unfilled_filter',
    'allow_empty_selection' => true,
    'run' => static function (array $ids, array $params): array {
        $filters = is_array($params['_list_filters'] ?? null) ? $params['_list_filters'] : [];
        if ($ids === []) {
            if (!PollInvitesRepository::hasListScope($filters)) {
                return [
                    'done' => 0,
                    'skipped' => [],
                    'error' => t('poll_invites.bulk.need_filter'),
                ];
            }
            $n = PollInvitesRepository::countUnfilledMatching($filters);
            if ($n >= PollInvitesLongJob::ASYNC_THRESHOLD) {
                // Hand off to LongJob UI (list page reads session flag).
                if (session_status() === PHP_SESSION_ACTIVE) {
                    $_SESSION['poll_invites_longjob'] = [
                        'type' => PollInvitesLongJob::TYPE_DELETE_UNFILLED,
                        'filters' => $filters,
                        'at' => time(),
                    ];
                }
                return [
                    'done' => 0,
                    'skipped' => [],
                    'message' => t('poll_invites.longjob.delete_queued', ['n' => (string)$n]),
                ];
            }
            $done = PollInvitesRepository::deleteUnfilledMatching($filters);
            return ['done' => $done, 'skipped' => []];
        }
        return PollInvitesRepository::deleteUnfilledByIds($ids, $filters);
    },
]);
EventBus::on('core.bulk.check_item', static function (array $payload): array {
    if (($payload['list_id'] ?? '') !== 'poll_invites' || ($payload['action'] ?? '') !== 'delete_unfilled') {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    $row = $id > 0 ? PollInvitesRepository::find($id) : null;
    if ($row === null) {
        $payload['blocked'] = true;
        $payload['reason'] = t('poll_invites.err.not_found', ['id' => $id]);
        return $payload;
    }
    if (!PollInvitesRepository::isUnfilledInvite($row)) {
        $payload['blocked'] = true;
        $payload['reason'] = t('poll_invites.bulk.not_unfilled');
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
    foreach (PollInvitesRepository::noticesForUser(Auth::userId()) as $n) {
        $notices[] = $n;
    }
    return $notices;
});

// Calendar “review asked” UI + oral settings live in poll_speech when enabled.
// Fallback hub section on /polls/settings only if poll_speech is off.
EventBus::on('polls.settings.sections', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    if (ModuleManager::isEnabled('poll_speech')) {
        return $payload;
    }
    $pollOptions = class_exists('PollsRepository', false) ? PollsRepository::rootNames(true) : [];
    $payload['html'] = (string)($payload['html'] ?? '') . View::capture('_settings_section', [
        'cfg' => PollInvitesConfig::formValues(),
        'pollOptions' => $pollOptions,
    ], 'poll_invites');
    return $payload;
});

EventBus::on('polls.settings.save', static function ($payload) {
    if (!is_array($payload) || !Auth::capability('SUPERADMIN_ACCESS')) {
        return $payload;
    }
    if (ModuleManager::isEnabled('poll_speech')) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    if (!isset($post['poll_invites_settings_save'])) {
        return $payload;
    }
    PollInvitesConfig::saveFromPost($post);
    return $payload;
});


EventBus::on('client_portal.sections', static function (array $payload): array {
    $sections = is_array($payload['sections'] ?? null) ? $payload['sections'] : [];
    $sections[] = [
        'id' => 'polls',
        'module' => 'poll_invites',
        'title' => t('poll_invites.portal.section'),
        'weight' => 35,
        'nav' => true,
        'home_card' => true,
    ];
    $payload['sections'] = $sections;
    return $payload;
});

EventBus::on('client_portal.home', static function (array $payload): array {
    $cards = is_array($payload['cards'] ?? null) ? $payload['cards'] : [];
    foreach ($cards as $i => $card) {
        if (!is_array($card) || (string)($card['id'] ?? '') !== 'polls') {
            continue;
        }
        $cards[$i]['html'] = '<p class="muted">' . e(t('poll_invites.portal.home_card')) . '</p>';
    }
    $payload['cards'] = $cards;
    return $payload;
});

EventBus::on('client_portal.render', static function (array $payload): array {
    if ((string)($payload['section'] ?? '') !== 'polls') {
        return $payload;
    }
    $clientId = (int)($payload['client_id'] ?? 0);
    $list = PollInvitesRepository::list(['q' => (string)$clientId, 'limit' => 50, 'offset' => 0]);
    $items = [];
    foreach (($list['items'] ?? []) as $row) {
        if (is_array($row) && (int)($row['id_user'] ?? 0) === $clientId) {
            $items[] = $row;
        }
    }
    ob_start();
    echo '<h2>' . e(t('poll_invites.portal.section')) . '</h2>';
    if ($items === []) {
        echo '<p class="muted">' . e(t('poll_invites.portal.empty')) . '</p>';
    } else {
        echo '<ul>';
        foreach ($items as $row) {
            $code = (string)($row['code'] ?? '');
            $done = (int)($row['dt_completed'] ?? 0) > 0;
            echo '<li>';
            if ($code !== '' && !$done) {
                echo '<a href="/q/' . rawurlencode($code) . '">' . e(t('poll_invites.portal.open')) . '</a>';
            } else {
                echo e($code !== '' ? $code : ('#' . (int)$row['id']));
            }
            if ($done) {
                echo ' — ' . e(t('poll_invites.portal.done'));
            }
            echo '</li>';
        }
        echo '</ul>';
    }
    $payload['html'] = (string)ob_get_clean();
    return $payload;
});

EventBus::on('projects.link_types.collect', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $payload['types'][] = [
        'type' => 'poll_invite',
        'label' => t('projects.links.type.poll_invite'),
        'module' => 'poll_invites',
        'permission' => 'poll_invites.view',
        'resolve' => static function (array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Database::pdo()->prepare(
                "SELECT i.ID, i.CODE, i.DT_CREATE, i.DT_COMPLETED, p.NAME AS POLL_NAME
                 FROM base_poll_invites i
                 LEFT JOIN base_polls p ON p.ID = i.ID_POLL
                 WHERE i.ID IN ({$in})"
            );
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $pname = trim((string)($r['POLL_NAME'] ?? ''));
                $code = trim((string)($r['CODE'] ?? ''));
                $dt = (int)($r['DT_CREATE'] ?? 0) > 0 ? date('d.m.Y', (int)$r['DT_CREATE']) : '';
                $sub = array_filter([$code, $dt]);
                $out[$id] = [
                    'title' => ($pname !== '' ? $pname : 'Invite') . ' #' . $id,
                    'subtitle' => implode(' · ', $sub),
                    'url' => '/poll-invites/' . $id,
                    'badge' => (int)($r['DT_COMPLETED'] ?? 0) > 0 ? 'OK' : '',
                ];
            }
            return $out;
        },
        'search' => static function (string $q, int $limit): array {
            $pdo = Database::pdo();
            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = $pdo->prepare(
                    'SELECT i.ID, i.CODE, i.DT_CREATE, p.NAME AS POLL_NAME
                     FROM base_poll_invites i
                     LEFT JOIN base_polls p ON p.ID = i.ID_POLL
                     WHERE i.CODE LIKE ? OR p.NAME LIKE ? OR CAST(i.ID AS CHAR) LIKE ?
                     ORDER BY i.ID DESC LIMIT ' . (int)$limit
                );
                $stmt->execute([$like, $like, $like]);
            } else {
                $stmt = $pdo->query(
                    'SELECT i.ID, i.CODE, i.DT_CREATE, p.NAME AS POLL_NAME
                     FROM base_poll_invites i
                     LEFT JOIN base_polls p ON p.ID = i.ID_POLL
                     ORDER BY i.ID DESC LIMIT ' . (int)$limit
                );
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $pname = trim((string)($r['POLL_NAME'] ?? ''));
                $code = trim((string)($r['CODE'] ?? ''));
                $dt = (int)($r['DT_CREATE'] ?? 0) > 0 ? date('d.m.Y', (int)$r['DT_CREATE']) : '';
                $out[] = [
                    'id' => $id,
                    'title' => ($pname !== '' ? $pname : 'Invite') . ' #' . $id,
                    'subtitle' => implode(' · ', array_filter([$code, $dt])),
                ];
            }
            return $out;
        },
    ];
    return $payload;
});
