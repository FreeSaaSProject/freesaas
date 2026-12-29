<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/CrmSyncContext.php';
require_once __DIR__ . '/lib/CrmPipelinesRepository.php';
require_once __DIR__ . '/lib/CrmCompaniesRepository.php';
require_once __DIR__ . '/lib/CrmCompanyTagsRepository.php';
require_once __DIR__ . '/lib/CrmDealsRepository.php';
require_once __DIR__ . '/lib/CrmCustomFieldsRepository.php';
require_once __DIR__ . '/lib/CrmNotesRepository.php';
require_once __DIR__ . '/lib/CrmUi.php';
require_once __DIR__ . '/lib/CrmTimeline.php';
require_once __DIR__ . '/lib/CrmContactResolver.php';
require_once __DIR__ . '/lib/CrmLinksRepository.php';
require_once __DIR__ . '/lib/CrmTickets.php';
require_once __DIR__ . '/lib/CrmPolls.php';
require_once __DIR__ . '/lib/CrmCommunicationsRepository.php';
require_once __DIR__ . '/lib/CrmQa.php';
require_once __DIR__ . '/lib/CrmDesk.php';
require_once __DIR__ . '/lib/CrmActivitiesRepository.php';
require_once __DIR__ . '/lib/CrmContactCenter.php';
require_once __DIR__ . '/lib/CrmDealProductsRepository.php';
require_once __DIR__ . '/lib/CrmRobotsRepository.php';
require_once __DIR__ . '/lib/CrmActivity.php';

Assets::register('crm', [
    'css' => ['crm.css'],
    'js' => ['crm.js'],
]);

ModuleManager::registerMenuGroup('crm.menu.group', 410, '/crm/deals', '🤝');

$pages = [
    '/crm' => ['permission' => 'crm.view', 'methods' => ['GET'], 'file' => 'home.php'],
    '/crm/companies' => ['permission' => 'crm.view', 'methods' => ['GET', 'POST'], 'file' => 'companies_list.php'],
    '/crm/companies/new' => ['permission' => 'crm.edit', 'methods' => ['GET', 'POST'], 'file' => 'company_edit.php'],
    '/crm/companies/{id}' => ['permission' => 'crm.view', 'methods' => ['GET', 'POST'], 'file' => 'company_view.php'],
    '/crm/companies/{id}/edit' => ['permission' => 'crm.edit', 'methods' => ['GET', 'POST'], 'file' => 'company_edit.php'],
    '/crm/company-tags' => ['permission' => 'crm.edit', 'methods' => ['GET', 'POST'], 'file' => 'company_tags.php'],
    '/crm/company-tags/new' => ['permission' => 'crm.edit', 'methods' => ['GET', 'POST'], 'file' => 'company_tag_edit.php'],
    '/crm/company-tags/{id}/edit' => ['permission' => 'crm.edit', 'methods' => ['GET', 'POST'], 'file' => 'company_tag_edit.php'],
    '/crm/deals' => ['permission' => 'crm.view', 'methods' => ['GET', 'POST'], 'file' => 'deals_list.php'],
    '/crm/activities' => ['permission' => 'crm.view', 'methods' => ['GET', 'POST'], 'file' => 'activities_list.php'],
    '/crm/deals/new' => ['permission' => 'crm.edit', 'methods' => ['GET', 'POST'], 'file' => 'deal_edit.php'],
    '/crm/deals/quick' => ['permission' => 'crm.edit', 'methods' => ['GET', 'POST'], 'file' => 'deal_quick.php'],
    '/crm/deals/{id}' => ['permission' => 'crm.view', 'methods' => ['GET', 'POST'], 'file' => 'deal_view.php'],
    '/crm/deals/{id}/edit' => ['permission' => 'crm.edit', 'methods' => ['GET', 'POST'], 'file' => 'deal_edit.php'],
    '/crm/pipelines' => ['permission' => 'crm.pipelines', 'methods' => ['GET', 'POST'], 'file' => 'pipelines_list.php'],
    '/crm/pipelines/new' => ['permission' => 'crm.pipelines', 'methods' => ['GET', 'POST'], 'file' => 'pipeline_edit.php'],
    '/crm/pipelines/{id}/edit' => ['permission' => 'crm.pipelines', 'methods' => ['GET', 'POST'], 'file' => 'pipeline_edit.php'],
    '/crm/stages/new' => ['permission' => 'crm.pipelines', 'methods' => ['GET', 'POST'], 'file' => 'stage_edit.php'],
    '/crm/stages/{id}/edit' => ['permission' => 'crm.pipelines', 'methods' => ['GET', 'POST'], 'file' => 'stage_edit.php'],
    '/crm/fields' => ['permission' => 'crm.fields', 'methods' => ['GET'], 'file' => 'fields_list.php'],
    '/crm/fields/new' => ['permission' => 'crm.fields', 'methods' => ['GET', 'POST'], 'file' => 'field_edit.php'],
    '/crm/fields/{id}/edit' => ['permission' => 'crm.fields', 'methods' => ['GET', 'POST'], 'file' => 'field_edit.php'],
    // Robots: route always registered; the page shows an enable hint while robots=0.
    '/crm/robots' => ['permission' => 'crm.pipelines', 'methods' => ['GET', 'POST'], 'file' => 'robots.php'],
    '/crm/contact-center' => ['permission' => 'crm.view', 'methods' => ['GET'], 'file' => 'contact_center.php'],
    // Catalog product search for deal line items (same UX as calendar event basket).
    '/crm/products' => ['permission' => 'crm.edit', 'methods' => ['GET'], 'file' => 'products.php'],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    ModuleManager::registerRoute($path, [
        'module' => 'crm',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/crm/pages/' . $file);
        },
    ]);
}

// Desk / robots / contact-center flags — director-only settings UI (writes cfg/modules/crm.ini).
ModuleManager::registerRoute('/crm/settings', [
    'module' => 'crm',
    'methods' => ['GET', 'POST'],
    'capability' => 'SUPERADMIN_ACCESS',
    'handler' => static function (): void {
        require base_path('modules/crm/pages/settings.php');
    },
]);

// Communication log (agents and staff): list, log (stop-list + frequency guard), contact check.
ModuleManager::registerRoute('/crm/communications', [
    'module' => 'crm',
    'methods' => ['GET'],
    'permission' => 'crm.view',
    'handler' => static function (): void {
        require base_path('modules/crm/pages/communications_list.php');
    },
]);
ModuleManager::registerRoute('/crm/communications/log', [
    'module' => 'crm',
    'methods' => ['POST'],
    'permission' => 'crm.edit',
    'handler' => static function (): void {
        require base_path('modules/crm/pages/communications_log.php');
    },
]);
ModuleManager::registerRoute('/crm/communications/check', [
    'module' => 'crm',
    'methods' => ['GET'],
    'permission' => 'crm.view',
    'handler' => static function (): void {
        require base_path('modules/crm/pages/communications_check.php');
    },
]);

BulkActions::register('crm_companies', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'crm.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => CrmCompaniesRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
BulkActions::register('crm_companies', 'assign_tag', [
    'label' => 'crm.bulk.assign_tag',
    'permission' => 'crm.edit',
    'fields' => [
        [
            'name' => 'tag_id',
            'type' => 'select',
            'label' => 'crm.tag.name',
            'required' => true,
            'options' => static function (): array {
                return CrmCompanyTagsRepository::names(true);
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        $tagId = (int)($params['tag_id'] ?? 0);
        if ($tagId < 1) {
            return ['done' => 0, 'skipped' => $ids];
        }
        return ['done' => CrmCompaniesRepository::addTagToCompanies($ids, $tagId), 'skipped' => []];
    },
]);
BulkActions::register('crm_companies', 'unassign_tag', [
    'label' => 'crm.bulk.unassign_tag',
    'permission' => 'crm.edit',
    'fields' => [
        [
            'name' => 'tag_id',
            'type' => 'select',
            'label' => 'crm.tag.name',
            'required' => true,
            'options' => static function (): array {
                return CrmCompanyTagsRepository::names(false);
            },
        ],
    ],
    'run' => static function (array $ids, array $params): array {
        $tagId = (int)($params['tag_id'] ?? 0);
        if ($tagId < 1) {
            return ['done' => 0, 'skipped' => $ids];
        }
        return ['done' => CrmCompaniesRepository::removeTagFromCompanies($ids, $tagId), 'skipped' => []];
    },
]);
BulkActions::register('crm_company_tags', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'crm.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => CrmCompanyTagsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
BulkActions::register('crm_deals', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'crm.delete',
    'confirm' => 'core.bulk.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return ['done' => CrmDealsRepository::deleteByIds($ids), 'skipped' => []];
    },
]);
if (CrmDesk::bulkAssign()) {
    BulkActions::register('crm_deals', 'assign_responsible', [
        'label' => 'crm.bulk.assign_responsible',
        'permission' => 'crm.edit',
        'fields' => [
            [
                'name' => 'responsible_user_id',
                'type' => 'select',
                'label' => 'crm.col.responsible',
                'required' => true,
                'options' => static function (): array {
                    return CrmUi::staffOptions();
                },
            ],
        ],
        'run' => static function (array $ids, array $params): array {
            $uid = (int)($params['responsible_user_id'] ?? 0);
            if ($uid < 1) {
                return ['done' => 0, 'skipped' => $ids];
            }

            return ['done' => CrmDealsRepository::setResponsibleByIds($ids, $uid), 'skipped' => []];
        },
    ]);
    BulkActions::register('crm_deals', 'move_stage', [
        'label' => 'crm.bulk.move_stage',
        'permission' => 'crm.edit',
        'fields' => [
            [
                'name' => 'stage_id',
                'type' => 'select',
                'label' => 'crm.col.stage',
                'required' => true,
                'options' => static function (): array {
                    $out = [];
                    foreach (CrmPipelinesRepository::listPipelines(true) as $p) {
                        $pid = (int)$p['id'];
                        foreach (CrmPipelinesRepository::listStages($pid, true) as $s) {
                            $out[(int)$s['id']] = (string)$p['name'] . ' · ' . (string)$s['name'];
                        }
                    }

                    return $out;
                },
            ],
        ],
        'run' => static function (array $ids, array $params): array {
            $sid = (int)($params['stage_id'] ?? 0);
            if ($sid < 1) {
                return ['done' => 0, 'skipped' => $ids];
            }

            return ['done' => CrmDealsRepository::moveStageByIds($ids, $sid), 'skipped' => []];
        },
    ]);
}

EventBus::on('core.news_item.section', static function ($payload) {
    if (!is_array($payload) || !empty($payload['is_folder']) || !Auth::can('crm.view')) {
        return $payload;
    }
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    if ((int)($row['TYPE'] ?? 0) !== 2) {
        return $payload;
    }
    $deals = CrmTickets::dealsForTicket((int)($row['ID'] ?? 0));
    if ($deals === []) {
        return $payload;
    }
    $html = '<section class="crm-news-deals crm-panel"><strong>' . te('crm.tickets.on_ticket') . '</strong><ul>';
    foreach ($deals as $d) {
        $html .= '<li><a href="' . e($d['url']) . '">' . e($d['title']) . '</a>'
            . ' <span class="crm-stage-pill crm-sem-' . e(strtolower($d['stage_semantic'])) . '">' . e($d['stage_name']) . '</span>'
            . ($d['company_name'] !== '' ? ' <span class="muted">' . e($d['company_name']) . '</span>' : '')
            . '</li>';
    }
    $html .= '</ul></section>';
    Assets::need('crm');
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('core.news_item.agent', static function ($payload) {
    if (!is_array($payload) || !Auth::can('crm.view')) {
        return $payload;
    }
    $deals = CrmTickets::dealsForTicket((int)($payload['id'] ?? 0));
    if ($deals !== []) {
        $payload['extensions']['crm'] = ['deals' => $deals];
    }
    return $payload;
});

// Communications appear in the deal timeline next to notes and stage changes.
EventBus::on('crm.deal.timeline', static function ($payload) {
    if (!is_array($payload) || !class_exists('CrmCommunicationsRepository', false)) {
        return $payload;
    }
    $dealId = (int)($payload['deal_id'] ?? 0);
    if ($dealId < 1) {
        return $payload;
    }
    foreach (CrmCommunicationsRepository::timelineForDeal($dealId) as $c) {
        $payload['items'][] = [
            'type' => 'communication',
            'id' => (int)$c['id'],
            'at' => (int)$c['created_at'],
            'author_id' => (int)$c['author_user_id'],
            'text' => trim(
                (string)$c['channel'] . ' / ' . (string)$c['direction']
                . ($c['subject'] !== '' ? ': ' . (string)$c['subject'] : '')
                . ($c['summary'] !== null && $c['summary'] !== '' ? ' — ' . (string)$c['summary'] : '')
            ),
            'kind_label' => t('crm.comm.kind'),
        ];
    }
    return $payload;
});

// Robots (crm.ini robots=1): run «stage entered → action» rules. Bridge-origin changes are skipped.
EventBus::on('crm.deal.stage_changed', static function ($payload) {
    if (!is_array($payload) || !CrmDesk::robots() || CrmSyncContext::isExternal()) {
        return $payload;
    }
    CrmRobotsRepository::runForStage((int)($payload['id'] ?? 0), (int)($payload['to_stage_id'] ?? 0));
    return $payload;
});

// Mail inbox message actions: «Create CRM lead» (mail emits mail.inbox.message_actions; no hard coupling).
EventBus::on('mail.inbox.message_actions', static function ($payload) {
    if (!is_array($payload) || !Auth::can('crm.edit')) {
        return $payload;
    }
    $m = is_array($payload['message'] ?? null) ? $payload['message'] : [];
    $addr = trim((string)($m['from'] ?? ''));
    if ($addr === '') {
        return $payload;
    }
    $text = trim((string)($m['text'] ?? ''));
    $prefill = array_filter([
        'contact_mail' => $addr,
        'contact_name' => trim((string)($m['from_name'] ?? '')),
        'title' => trim((string)($m['subject'] ?? '')),
        'source' => 'mail',
        'notes' => mb_substr($text, 0, 1000),
    ], static fn (string $v): bool => $v !== '');
    $payload['actions'][] = [
        'label' => t('crm.mail.create_lead'),
        'href' => '/crm/deals/quick?' . http_build_query(['prefill' => $prefill]),
        'kind' => 'crm_lead',
    ];
    return $payload;
});

EventBus::on('poll_invites.completed', static function ($payload) {
    return is_array($payload) ? CrmPolls::onCompleted($payload) : $payload;
});
EventBus::on('poll_invites.refilled', static function ($payload) {
    return is_array($payload) ? CrmPolls::onRefilled($payload) : $payload;
});
EventBus::on('poll_invites.public.context', static function ($payload) {
    return is_array($payload) ? CrmPolls::onPublicContext($payload) : $payload;
});

EventBus::on('clients.view.profile', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $clientId = (int)($payload['id'] ?? 0);
    if ($clientId < 1) {
        return $payload;
    }
    $companies = CrmCompaniesRepository::forClient($clientId);
    $deals = CrmDealsRepository::list(['client_id' => $clientId, 'limit' => 20, 'offset' => 0]);
    $html = '<section class="crm-client-profile"><h3>' . te('crm.profile.companies') . '</h3>';
    if ($companies === []) {
        $html .= '<p class="muted">' . te('crm.profile.none') . '</p>';
    } else {
        $html .= '<ul>';
        foreach ($companies as $c) {
            $html .= '<li><a href="/crm/companies/' . (int)$c['id'] . '">' . e((string)$c['name']) . '</a></li>';
        }
        $html .= '</ul>';
    }
    $html .= '<h3>' . te('crm.profile.deals') . '</h3>';
    if ($deals['items'] === []) {
        $html .= '<p class="muted">' . te('crm.profile.none') . '</p>';
    } else {
        $html .= '<ul>';
        foreach ($deals['items'] as $d) {
            $html .= '<li><a href="/crm/deals/' . (int)$d['id'] . '">' . e((string)$d['title']) . '</a>'
                . ' <span class="muted">' . e((string)($d['stage_name'] ?? '')) . '</span></li>';
        }
        $html .= '</ul>';
    }
    $html .= '</section>';
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('projects.link_types.collect', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $payload['types'][] = [
        'type' => 'crm_company',
        'label' => t('projects.links.type.crm_company'),
        'module' => 'crm',
        'permission' => 'crm.view',
        'resolve' => static function (array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Database::pdo()->prepare("SELECT id, name, inn, phone, email FROM base_crm_companies WHERE id IN ({$in})");
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['id'];
                $sub = array_filter([
                    trim((string)($r['inn'] ?? '')) !== '' ? (t('crm.complete.short.inn') . ' ' . $r['inn']) : '',
                    (string)($r['phone'] ?? ''),
                    (string)($r['email'] ?? ''),
                ]);
                $out[$id] = [
                    'title' => trim((string)($r['name'] ?? '')) !== '' ? (string)$r['name'] : ('#' . $id),
                    'subtitle' => implode(' · ', $sub),
                    'url' => '/crm/companies/' . $id,
                    'badge' => '',
                ];
            }
            return $out;
        },
        'search' => static function (string $q, int $limit): array {
            $pdo = Database::pdo();
            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = $pdo->prepare('SELECT id, name, inn, phone FROM base_crm_companies WHERE name LIKE ? OR inn LIKE ? OR phone LIKE ? ORDER BY id DESC LIMIT ' . (int)$limit);
                $stmt->execute([$like, $like, $like]);
            } else {
                $stmt = $pdo->query('SELECT id, name, inn, phone FROM base_crm_companies ORDER BY id DESC LIMIT ' . (int)$limit);
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['id'];
                $sub = array_filter([
                    trim((string)($r['inn'] ?? '')) !== '' ? (t('crm.complete.short.inn') . ' ' . $r['inn']) : '',
                    (string)($r['phone'] ?? ''),
                ]);
                $out[] = [
                    'id' => $id,
                    'title' => trim((string)($r['name'] ?? '')) !== '' ? (string)$r['name'] : ('#' . $id),
                    'subtitle' => implode(' · ', $sub),
                ];
            }
            return $out;
        },
    ];

    $payload['types'][] = [
        'type' => 'crm_deal',
        'label' => t('projects.links.type.crm_deal'),
        'module' => 'crm',
        'permission' => 'crm.view',
        'resolve' => static function (array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Database::pdo()->prepare("SELECT id, title, amount, currency FROM base_crm_deals WHERE id IN ({$in})");
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['id'];
                $amt = (float)($r['amount'] ?? 0);
                $cur = trim((string)($r['currency'] ?? ''));
                $out[$id] = [
                    'title' => trim((string)($r['title'] ?? '')) !== '' ? (string)$r['title'] : ('#' . $id),
                    'subtitle' => $amt > 0 ? (number_format($amt, 0, '.', ' ') . ($cur !== '' ? ' ' . $cur : '')) : '',
                    'url' => '/crm/deals/' . $id,
                    'badge' => '',
                ];
            }
            return $out;
        },
        'search' => static function (string $q, int $limit): array {
            $pdo = Database::pdo();
            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = $pdo->prepare('SELECT id, title, amount, currency FROM base_crm_deals WHERE title LIKE ? ORDER BY id DESC LIMIT ' . (int)$limit);
                $stmt->execute([$like]);
            } else {
                $stmt = $pdo->query('SELECT id, title, amount, currency FROM base_crm_deals ORDER BY id DESC LIMIT ' . (int)$limit);
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['id'];
                $amt = (float)($r['amount'] ?? 0);
                $cur = trim((string)($r['currency'] ?? ''));
                $out[] = [
                    'id' => $id,
                    'title' => trim((string)($r['title'] ?? '')) !== '' ? (string)$r['title'] : ('#' . $id),
                    'subtitle' => $amt > 0 ? (number_format($amt, 0, '.', ' ') . ($cur !== '' ? ' ' . $cur : '')) : '',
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
    if ($id < 1 || ($p['module'] ?? '') !== 'crm') {
        return $p;
    }
    if (($p['entity'] ?? '') === 'deal') {
        $p['path'] = '/crm/deals/' . $id;
    } elseif (($p['entity'] ?? '') === 'company') {
        $p['path'] = '/crm/companies/' . $id;
    }
    return $p;
});

CrmActivity::register();
