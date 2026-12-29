<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/DocsConfig.php';
require_once __DIR__ . '/lib/DocsOrgAssets.php';
require_once __DIR__ . '/lib/DocsInnLookup.php';
require_once __DIR__ . '/lib/DocsSchema.php';
require_once __DIR__ . '/lib/DocsSeed.php';
require_once __DIR__ . '/lib/DocsDefsRepository.php';
require_once __DIR__ . '/lib/DocsInstancesRepository.php';
require_once __DIR__ . '/lib/DocsHtml.php';
require_once __DIR__ . '/lib/DocsQr.php';
require_once __DIR__ . '/lib/DocsRender.php';
require_once __DIR__ . '/lib/DocsSpawner.php';
require_once __DIR__ . '/lib/DocsProposals.php';
require_once __DIR__ . '/lib/DocsLegacy.php';
require_once __DIR__ . '/lib/DocsMoney.php';
require_once __DIR__ . '/lib/DocsSample.php';
require_once __DIR__ . '/lib/DocsLibrary.php';
require_once __DIR__ . '/lib/DocsFillTemplates.php';
require_once __DIR__ . '/lib/DocsCrmUi.php';
require_once __DIR__ . '/lib/DocsInstanceForm.php';

Assets::register('docs', [
    'css' => ['docs.css'],
    'js' => ['docs.js'],
]);
ModuleManager::registerMenuGroup('docs.menu.group', 420, '/documents', '📄');

$pages = [
    '/documents' => ['permission' => 'docs.view', 'methods' => ['GET', 'POST'], 'file' => 'list.php'],
    '/documents/new' => ['permission' => 'docs.edit', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/documents/{id}/edit' => ['permission' => 'docs.view', 'methods' => ['GET', 'POST'], 'file' => 'edit.php'],
    '/documents/{id}/print' => ['permission' => 'docs.print', 'methods' => ['GET', 'POST'], 'file' => 'print.php'],
    '/documents/event/{id}/print-all' => ['permission' => 'docs.print', 'methods' => ['GET', 'POST'], 'file' => 'print_event.php'],
    '/documents/defs' => ['permission' => 'docs.manage', 'methods' => ['GET'], 'file' => 'defs.php'],
    '/documents/defs/new' => ['permission' => 'docs.manage', 'methods' => ['GET', 'POST'], 'file' => 'def_edit.php'],
    '/documents/defs/import' => ['permission' => 'docs.manage', 'methods' => ['GET', 'POST'], 'file' => 'def_import.php'],
    '/documents/defs/import/sample' => ['permission' => 'docs.manage', 'methods' => ['GET'], 'file' => 'def_sample.php'],
    '/documents/defs/{id}/export' => ['permission' => 'docs.manage', 'methods' => ['GET'], 'file' => 'def_export.php'],
    '/documents/defs/{id}/sample' => ['permission' => 'docs.print', 'methods' => ['GET'], 'file' => 'def_sample.php'],
    '/documents/defs/{id}/edit' => ['permission' => 'docs.manage', 'methods' => ['GET', 'POST'], 'file' => 'def_edit.php'],
    '/documents/clients/{id}/profile' => ['permission' => 'docs.medical', 'methods' => ['GET'], 'file' => 'client_profile.php'],
    '/documents/clients/{id}/medcard' => ['permission' => 'docs.medical', 'methods' => ['GET'], 'file' => 'client_dossier.php'],
    '/documents/fill-templates' => ['permission' => 'docs.medical', 'methods' => ['GET', 'POST'], 'file' => 'fill_templates.php'],
    '/documents/settings' => ['capability' => 'SUPERADMIN_ACCESS', 'methods' => ['GET', 'POST'], 'file' => 'settings.php'],
];
foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'docs',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/docs/pages/' . $file);
        },
    ];
    if (!empty($def['permission'])) {
        $route['permission'] = (string)$def['permission'];
    }
    if (!empty($def['capability'])) {
        $route['capability'] = (string)$def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

// Public archive gate: 404 unless qr_archive=1; staff sign requires docs.sign in handler.
ModuleManager::registerRoute('/documents/qr/{hash}', [
    'module' => 'docs',
    'methods' => ['GET', 'POST'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/docs/pages/qr.php');
    },
]);

// Public client share link for non-medical documents (view, print, acknowledge).
ModuleManager::registerRoute('/documents/s/{token}', [
    'module' => 'docs',
    'methods' => ['GET', 'POST'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/docs/pages/share.php');
    },
]);

EventBus::on('crm.deal.timeline', static function ($payload) {
    if (!is_array($payload) || !DocsInstancesRepository::b2bShareReady()) {
        return $payload;
    }
    $dealId = (int)($payload['deal_id'] ?? 0);
    if ($dealId < 1) {
        return $payload;
    }
    $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
    foreach (DocsInstancesRepository::listForDeal($dealId) as $doc) {
        $docId = (int)$doc['id'];
        $label = (string)$doc['def_name'] . ' #' . $docId;
        $items[] = [
            'type' => 'docs',
            'id' => 'doc-' . $docId,
            'at' => (int)$doc['dt_create'],
            'author_id' => (int)$doc['id_admin_create'],
            'kind_label' => t('docs.crm.timeline_created'),
            'html' => '<a href="/documents/' . $docId . '/edit">' . e($label) . '</a> (' . e(DocsDefsRepository::kindLabel((string)$doc['kind'])) . ')',
        ];
        if ((int)$doc['dt_client_ack'] > 0) {
            $ackText = t('docs.crm.timeline_acked', [
                'doc' => $label,
                'name' => (string)$doc['client_ack_name'],
            ]);
            if (trim((string)$doc['client_ack_note']) !== '') {
                $ackText .= ' — ' . (string)$doc['client_ack_note'];
            }
            $items[] = [
                'type' => 'docs_ack',
                'id' => 'doc-ack-' . $docId,
                'at' => (int)$doc['dt_client_ack'],
                'author_id' => 0,
                'kind_label' => t('docs.crm.timeline_ack_label'),
                'text' => $ackText,
            ];
        }
    }
    $payload['items'] = $items;
    return $payload;
});

EventBus::on('crm.deal.sections', static function ($payload) {
    if (!is_array($payload) || !Auth::can('docs.view') || !DocsInstancesRepository::tableReady()) {
        return $payload;
    }
    $deal = is_array($payload['deal'] ?? null) ? $payload['deal'] : [];
    $dealId = (int)($payload['deal_id'] ?? ($deal['id'] ?? 0));
    if ($dealId < 1) {
        return $payload;
    }
    $companyId = (int)($deal['company_id'] ?? 0);
    $clientId = DocsCrmUi::primaryClientId($dealId, $companyId);
    $docs = DocsInstancesRepository::b2bShareReady()
        ? DocsInstancesRepository::listForDeal($dealId)
        : [];
    $html = DocsCrmUi::sectionHtml(
        $docs,
        DocsCrmUi::commercialDefs(),
        $companyId,
        $dealId,
        $clientId,
        Auth::can('docs.edit'),
        DocsInstancesRepository::b2bShareReady()
    );
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

EventBus::on('crm.company.sections', static function ($payload) {
    if (!is_array($payload) || !Auth::can('docs.view') || !DocsInstancesRepository::tableReady()) {
        return $payload;
    }
    $company = is_array($payload['company'] ?? null) ? $payload['company'] : [];
    $companyId = (int)($payload['company_id'] ?? ($company['id'] ?? 0));
    if ($companyId < 1 || !DocsInstancesRepository::b2bShareReady()) {
        return $payload;
    }
    $clientId = DocsCrmUi::primaryClientId(0, $companyId);
    $html = DocsCrmUi::sectionHtml(
        DocsInstancesRepository::listForCompany($companyId),
        DocsCrmUi::commercialDefs(),
        $companyId,
        0,
        $clientId,
        Auth::can('docs.edit'),
        true
    );
    $payload['html'] = (string)($payload['html'] ?? '') . $html;
    return $payload;
});

BulkActions::register('docs_instances', 'delete', [
    'label' => 'core.bulk.delete',
    'permission' => 'docs.edit',
    'confirm' => 'docs.confirm_delete',
    'run' => static function (array $ids, array $params): array {
        return DocsInstancesRepository::deleteByIds($ids);
    },
]);

// Producers (audio, imports, agents) hand values to staff review instead of writing payloads.
EventBus::on('docs.instance.propose', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $payload['result'] = DocsProposals::propose($payload);
    return $payload;
});

EventBus::on('audio_llm.study.result', static function ($payload) {
    if (!is_array($payload) || !DocsProposals::tableReady()) {
        return $payload;
    }
    $payload['docs_proposed'] = DocsProposals::fromStudyResult($payload);
    return $payload;
});

EventBus::on('calendar.event.saved', static function ($payload) {
    if (!is_array($payload) || !DocsInstancesRepository::tableReady()) {
        return $payload;
    }
    $id = (int)($payload['id'] ?? 0);
    if ($id > 0) {
        DocsSpawner::ensureForEvent($id);
    }
    return $payload;
});

EventBus::on('calendar.event.actions', static function ($payload) {
    if (!is_array($payload) || !class_exists('DocsConfig', false) || !DocsConfig::canSeeEventDocs()) {
        return is_array($payload) ? $payload : [];
    }
    $eventId = (int)($payload['id'] ?? 0);
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    if ($eventId < 1 || !empty($payload['is_new']) || !empty($row['is_block'])) {
        return $payload;
    }
    $actions = is_array($payload['actions'] ?? null) ? $payload['actions'] : [];
    $actions[] = [
        'id' => 'docs',
        'icon' => '📄',
        'label' => t('docs.event.sec'),
        'href' => '#event-docs-sec',
        'order' => 60,
    ];
    if (Auth::can('docs.print')) {
        $actions[] = [
            'id' => 'print',
            'icon' => '🖨',
            'label' => t('docs.event.act_print'),
            'href' => '/documents/event/' . $eventId . '/print-all',
            'order' => 62,
        ];
    }
    $clientId = (int)($row['id_user'] ?? 0);
    if ($clientId > 0 && Auth::can('docs.medical')) {
        $actions[] = [
            'id' => 'medcard',
            'icon' => '🏥',
            'label' => t('docs.event.act_medcard'),
            'href' => '/documents/clients/' . $clientId . '/medcard',
            'order' => 64,
        ];
    }
    $payload['actions'] = $actions;
    return $payload;
});

EventBus::on('calendar.event.sections', static function ($payload) {
    if (!is_array($payload) || !DocsInstancesRepository::tableReady() || !DocsConfig::canSeeEventDocs()) {
        return $payload;
    }
    $eventId = (int)($payload['id'] ?? 0);
    if ($eventId < 1 || !empty($payload['is_new'])) {
        return $payload;
    }
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    if (!empty($row['is_block'])) {
        return $payload;
    }
    DocsSpawner::ensureForEvent($eventId);
    $instances = array_values(array_filter(
        DocsInstancesRepository::listForEvent($eventId),
        static fn(array $i): bool => DocsConfig::canSeeKind((string)$i['kind'])
    ));
    $manualDefs = [];
    if (Auth::can('docs.edit')) {
        foreach (DocsDefsRepository::listAll(true) as $def) {
            if (in_array($def['kind'], ['medcard_profile', 'medcard_dossier'], true) || !DocsConfig::canSeeKind($def['kind'])) {
                continue;
            }
            $manualDefs[] = $def;
        }
    }
    Assets::need('docs');
    $payload['html'] = ($payload['html'] ?? '') . View::capture('_event_docs', [
        'eventId' => $eventId,
        'clientId' => (int)($row['id_user'] ?? 0),
        'instances' => $instances,
        'manualDefs' => $manualDefs,
        'blocking' => DocsSpawner::eventMedcardBlocking($eventId),
    ], 'docs');
    return $payload;
});

EventBus::on('clients.view.profile', static function ($payload) {
    if (!is_array($payload) || !DocsInstancesRepository::tableReady() || !Auth::can('docs.view')) {
        return $payload;
    }
    $client = is_array($payload['client'] ?? null) ? $payload['client'] : [];
    $clientId = (int)($client['id'] ?? $payload['id'] ?? 0);
    if ($clientId < 1) {
        return $payload;
    }
    $counts = DocsInstancesRepository::list(['client' => $clientId, 'limit' => 1]);
    $profile = Auth::can('docs.medical') ? DocsInstancesRepository::latestForClient($clientId, 'medcard_profile') : null;
    Assets::need('docs');
    $payload['html'] = ($payload['html'] ?? '') . View::capture('_client_profile', [
        'clientId' => $clientId,
        'total' => (int)$counts['total'],
        'profile' => $profile,
        'canMedical' => Auth::can('docs.medical'),
        'canPrint' => Auth::can('docs.print'),
    ], 'docs');
    return $payload;
});

EventBus::on('procedures.edit.sections', static function ($payload) {
    if (!is_array($payload) || !DocsInstancesRepository::tableReady() || !Auth::can('docs.medical')) {
        return $payload;
    }
    $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
    $procId = (int)($payload['id'] ?? 0);
    if ($procId < 1) {
        return $payload;
    }
    $eventId = (int)($row['id_event_parent'] ?? 0);
    $sheets = DocsInstancesRepository::list(['procedure' => $procId, 'kind' => 'medcard_visit', 'limit' => 10])['items'];
    if ($sheets === [] && $eventId > 0) {
        foreach (DocsInstancesRepository::listForEvent($eventId) as $inst) {
            if ($inst['kind'] === 'medcard_visit') {
                $sheets[] = $inst;
            }
        }
    }
    $isMedical = DocsSpawner::isMedicalType((int)($row['type'] ?? 0));
    if ($sheets === [] && !$isMedical) {
        return $payload;
    }
    $visitDef = DocsDefsRepository::firstOfKind('medcard_visit');
    $payload['html'] = ($payload['html'] ?? '') . View::capture('_procedure_docs', [
        'procId' => $procId,
        'eventId' => $eventId,
        'clientId' => (int)($row['id_user'] ?? 0),
        'sheets' => $sheets,
        'visitDef' => $visitDef,
        'canEdit' => Auth::can('docs.edit'),
    ], 'docs');
    return $payload;
});

EventBus::on('projects.link_types.collect', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $payload['types'][] = [
        'type' => 'doc_instance',
        'label' => t('projects.links.type.doc_instance'),
        'module' => 'docs',
        'permission' => 'docs.view',
        'resolve' => static function (array $ids): array {
            $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $v): bool => $v > 0));
            if ($ids === []) {
                return [];
            }
            $in = implode(',', array_fill(0, count($ids), '?'));
            $stmt = Database::pdo()->prepare(
                "SELECT i.ID, i.STATUS, i.DT_CREATE, d.NAME AS DEF_NAME
                 FROM base_doc_instances i
                 LEFT JOIN base_doc_defs d ON d.ID = i.ID_DEF
                 WHERE i.ID IN ({$in})"
            );
            $stmt->execute($ids);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $name = trim((string)($r['DEF_NAME'] ?? ''));
                $dt = (int)($r['DT_CREATE'] ?? 0) > 0 ? date('d.m.Y H:i', (int)$r['DT_CREATE']) : (string)($r['DT_CREATE'] ?? '');
                $out[$id] = [
                    'title' => ($name !== '' ? $name : 'Doc') . ' #' . $id,
                    'subtitle' => $dt,
                    'url' => '/documents/' . $id . '/edit',
                    'badge' => (string)($r['STATUS'] ?? ''),
                ];
            }
            return $out;
        },
        'search' => static function (string $q, int $limit): array {
            $pdo = Database::pdo();
            if ($q !== '') {
                $like = '%' . $q . '%';
                $stmt = $pdo->prepare(
                    'SELECT i.ID, i.STATUS, i.DT_CREATE, d.NAME AS DEF_NAME
                     FROM base_doc_instances i
                     LEFT JOIN base_doc_defs d ON d.ID = i.ID_DEF
                     WHERE d.NAME LIKE ? OR CAST(i.ID AS CHAR) LIKE ?
                     ORDER BY i.ID DESC LIMIT ' . (int)$limit
                );
                $stmt->execute([$like, $like]);
            } else {
                $stmt = $pdo->query(
                    'SELECT i.ID, i.STATUS, i.DT_CREATE, d.NAME AS DEF_NAME
                     FROM base_doc_instances i
                     LEFT JOIN base_doc_defs d ON d.ID = i.ID_DEF
                     ORDER BY i.ID DESC LIMIT ' . (int)$limit
                );
            }
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $id = (int)$r['ID'];
                $name = trim((string)($r['DEF_NAME'] ?? ''));
                $dt = (int)($r['DT_CREATE'] ?? 0) > 0 ? date('d.m.Y H:i', (int)$r['DT_CREATE']) : (string)($r['DT_CREATE'] ?? '');
                $out[] = [
                    'id' => $id,
                    'title' => ($name !== '' ? $name : 'Doc') . ' #' . $id,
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
    if ($id > 0 && ($p['module'] ?? '') === 'docs' && ($p['entity'] ?? '') === 'doc') {
        $p['path'] = '/documents/' . $id . '/edit';
    }
    return $p;
});

EventBus::on('docs.instance.saved', static function ($p) {
    if (is_array($p)) {
        EventBus::emit('activity.record', [
            'module' => 'docs',
            'entity' => 'doc',
            'op' => !empty($p['is_new']) ? 'create' : 'update',
            'entity_id' => (int)($p['id'] ?? 0),
        ]);
    }
    return $p;
});
EventBus::on('docs.instance.confirmed', static function ($p) {
    if (is_array($p)) {
        EventBus::emit('activity.record', [
            'module' => 'docs',
            'entity' => 'doc',
            'op' => 'status_change',
            'entity_id' => (int)($p['id'] ?? 0),
            'user_id' => (int)($p['user_id'] ?? 0),
        ]);
    }
    return $p;
});
EventBus::on('activity.infer_target', static function ($p) {
    if (!is_array($p) || ($p['module'] ?? '') !== 'docs') {
        return $p;
    }
    $pattern = (string)($p['pattern'] ?? '');
    if (strpos($pattern, '/documents/defs') === 0 || strpos($pattern, '/documents/clients') === 0) {
        return $p;
    }
    if (strpos($pattern, '/documents') === 0) {
        $p['entity'] = 'doc';
    }
    return $p;
});
EventBus::on('activity.list_target', static function ($p) {
    if (!is_array($p) || (($p['module'] ?? '') !== '' && ($p['entity'] ?? '') !== '')) {
        return $p;
    }
    if ((string)($p['list_id'] ?? '') === 'docs_instances') {
        $p['module'] = 'docs';
        $p['entity'] = 'doc';
    }
    return $p;
});
