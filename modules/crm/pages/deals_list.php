<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$q = trim((string)($_GET['q'] ?? ''));
$viewParam = strtolower(trim((string)($_GET['view'] ?? '')));
if ($viewParam === 'kanban' || $viewParam === 'list') {
    $view = $viewParam;
} else {
    $view = CrmDesk::defaultView();
}
$pipelineId = (int)($_GET['pipeline_id'] ?? 0);
$stageId = (int)($_GET['stage_id'] ?? 0);
$companyId = (int)($_GET['company_id'] ?? 0);
$clientId = (int)($_GET['client_id'] ?? 0);
$responsibleRaw = trim((string)($_GET['responsible'] ?? ''));
$responsibleId = CrmUi::responsibleFilter($responsibleRaw);
$deskPreset = CrmDesk::activities() ? trim((string)($_GET['desk'] ?? '')) : '';
if (!in_array($deskPreset, ['overdue', 'today', 'no_act', ''], true)) {
    $deskPreset = '';
}
$source = CrmDesk::utmFilters() ? trim((string)($_GET['source'] ?? '')) : '';
$utmSource = CrmDesk::utmFilters() ? trim((string)($_GET['utm_source'] ?? '')) : '';
$utmMedium = CrmDesk::utmFilters() ? trim((string)($_GET['utm_medium'] ?? '')) : '';
$utmCampaign = CrmDesk::utmFilters() ? trim((string)($_GET['utm_campaign'] ?? '')) : '';
$amountMin = CrmDesk::utmFilters() ? trim((string)($_GET['amount_min'] ?? '')) : '';
$amountMax = CrmDesk::utmFilters() ? trim((string)($_GET['amount_max'] ?? '')) : '';
$createdFrom = CrmDesk::utmFilters() ? trim((string)($_GET['created_from'] ?? '')) : '';
$createdTo = CrmDesk::utmFilters() ? trim((string)($_GET['created_to'] ?? '')) : '';

$pipelines = CrmPipelinesRepository::pipelineNames(true);
if ($view === 'kanban' && ($pipelineId < 1 || !isset($pipelines[$pipelineId]))) {
    $pipelineId = CrmDealsRepository::defaultKanbanPipelineId(array_keys($pipelines));
}

$lq = ListQuery::resolve([
    'list_id' => 'crm_deals',
    'allowed' => CrmDealsRepository::listSortMap(),
    'default' => 'updated_at',
    'default_dir' => 'desc',
    'per_page' => 50,
]);

$filters = array_merge([
    'q' => $q,
    'view' => $view,
    'pipeline_id' => $pipelineId > 0 ? (string)$pipelineId : '',
    'stage_id' => $stageId > 0 ? (string)$stageId : '',
    'company_id' => $companyId > 0 ? (string)$companyId : '',
    'client_id' => $clientId > 0 ? (string)$clientId : '',
    'responsible' => $responsibleRaw,
    'desk' => $deskPreset,
    'source' => $source,
    'utm_source' => $utmSource,
    'utm_medium' => $utmMedium,
    'utm_campaign' => $utmCampaign,
    'amount_min' => $amountMin,
    'amount_max' => $amountMax,
    'created_from' => $createdFrom,
    'created_to' => $createdTo,
], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

BulkActions::tryHandle('crm_deals', '/crm/deals', $filters);

// Inline quick create on kanban (desk flag).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::can('crm.edit')
    && (string)($_POST['action'] ?? '') === 'inline_create' && CrmDesk::inlineCreate()) {
    try {
        $pipe = (int)($_POST['pipeline_id'] ?? $pipelineId);
        $stage = (int)($_POST['stage_id'] ?? 0);
        $title = trim((string)($_POST['title'] ?? ''));
        $amount = (float)($_POST['amount'] ?? 0);
        $phone = trim((string)($_POST['phone'] ?? ''));
        $name = trim((string)($_POST['contact_name'] ?? ''));
        if ($title === '') {
            $title = $name !== '' ? $name : t('crm.quick.default_title');
        }
        $clientIds = [];
        $primary = 0;
        if ($phone !== '' || $name !== '') {
            $res = CrmContactResolver::resolve([
                'name' => $name !== '' ? $name : $title,
                'tel' => $phone,
            ]);
            $clientIds = [$res['client_id']];
            $primary = $res['client_id'];
        }
        $id = CrmDealsRepository::create([
            'title' => $title,
            'pipeline_id' => $pipe,
            'stage_id' => $stage,
            'amount' => $amount,
            'responsible_user_id' => (int)Auth::userId(),
        ], $clientIds, $primary);
        if (AgentHttp::wantsJson()) {
            AgentHttp::emit(['ok' => true, 'id' => $id]);
            return;
        }
        flash_set('ok', t('crm.flash.saved'));
        redirect(ListQuery::url('/crm/deals', $filters, []));
    } catch (Throwable $e) {
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        flash_set('warn', $e->getMessage());
        redirect(ListQuery::url('/crm/deals', $filters, []));
    }
}

$staff = CrmUi::staffOptions($responsibleId > 0 ? [$responsibleId] : []);
$listOpts = [
    'q' => $q,
    'pipeline_id' => $pipelineId,
    'stage_id' => $stageId,
    'company_id' => $companyId,
    'client_id' => $clientId,
    'responsible_user_id' => $responsibleId,
    'source' => $source,
    'utm_source' => $utmSource,
    'utm_medium' => $utmMedium,
    'utm_campaign' => $utmCampaign,
    'amount_min' => $amountMin,
    'amount_max' => $amountMax,
    'created_from' => $createdFrom,
    'created_to' => $createdTo,
    'desk_preset' => $deskPreset,
];
$jsonFilters = [
    'q' => $q,
    'view' => $view,
    'pipeline_id' => $pipelineId,
    'stage_id' => $stageId,
    'company_id' => $companyId,
    'client_id' => $clientId,
    'responsible' => $responsibleRaw,
    'responsible_user_id' => $responsibleId,
    'desk' => $deskPreset,
    'source' => $source,
    'utm_source' => $utmSource,
    'utm_medium' => $utmMedium,
    'utm_campaign' => $utmCampaign,
];

$deskCounters = ['overdue' => 0, 'today' => 0, 'no_act' => 0];
if (CrmDesk::activities()) {
    $counterFilters = $listOpts;
    $counterFilters['desk_preset'] = '';
    $deskCounters = CrmActivitiesRepository::deskCounters($counterFilters);
}

$sources = CrmDesk::utmFilters() ? CrmDealsRepository::distinctSources($pipelineId) : [];

if ($view === 'kanban') {
    $columns = $pipelineId > 0 ? CrmDealsRepository::kanban($pipelineId, $listOpts) : [];
    $dealIds = [];
    foreach ($columns as &$col) {
        $col['items'] = CrmUi::withResponsibleNames($col['items']);
        foreach ($col['items'] as $d) {
            $dealIds[] = (int)$d['id'];
        }
    }
    unset($col);
    $badges = CrmDesk::activities() ? CrmActivitiesRepository::badgesForDeals($dealIds) : [];
    $contactsByDeal = [];
    if (CrmDesk::enabled() && $dealIds !== []) {
        foreach ($dealIds as $did) {
            $links = CrmDealsRepository::contactLinks($did);
            if ($links !== []) {
                $contactsByDeal[$did] = $links[0];
            }
        }
    }
    if ($wantsJson) {
        AgentHttp::emit([
            'ok' => true,
            'view' => 'kanban',
            'pipeline_id' => $pipelineId,
            'columns' => array_map(static function (array $c): array {
                return [
                    'stage_id' => (int)$c['stage']['id'],
                    'stage_name' => (string)$c['stage']['name'],
                    'stage_code' => (string)$c['stage']['code'],
                    'semantic' => (string)$c['stage']['semantic'],
                    'count' => $c['count'],
                    'sums' => $c['sums'],
                    'items' => $c['items'],
                ];
            }, $columns),
            'filters' => $jsonFilters,
            'pipelines' => $pipelines,
            'desk_counters' => $deskCounters,
        ]);
        return;
    }
    View::render('deals_kanban', [
        'title' => t('crm.deals.title'),
        'breadcrumbs' => Breadcrumbs::withHome([
            ['label' => t('crm.deals.title'), 'current' => true],
        ]),
        'columns' => $columns,
        'q' => $q,
        'pipelineId' => $pipelineId,
        'pipelines' => $pipelines,
        'responsibleRaw' => $responsibleRaw,
        'staff' => $staff,
        'filters' => $filters,
        'canEdit' => Auth::can('crm.edit'),
        'deskCounters' => $deskCounters,
        'deskPreset' => $deskPreset,
        'sources' => $sources,
        'source' => $source,
        'utmSource' => $utmSource,
        'utmMedium' => $utmMedium,
        'utmCampaign' => $utmCampaign,
        'amountMin' => $amountMin,
        'amountMax' => $amountMax,
        'createdFrom' => $createdFrom,
        'createdTo' => $createdTo,
        'activityBadges' => $badges,
        'contactsByDeal' => $contactsByDeal,
        'deskEnabled' => CrmDesk::enabled(),
        'deskActivities' => CrmDesk::activities(),
        'deskUtm' => CrmDesk::utmFilters(),
        'deskInline' => CrmDesk::inlineCreate(),
    ], 'layout', 'crm');
    return;
}

$result = CrmDealsRepository::list(array_merge($listOpts, [
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]));
$items = CrmUi::withResponsibleNames($result['items']);
$badges = CrmDesk::activities()
    ? CrmActivitiesRepository::badgesForDeals(array_map(static fn(array $d): int => (int)$d['id'], $items))
    : [];

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'view' => 'list',
        'total' => $result['total'],
        'items' => $items,
        'filters' => $jsonFilters,
        'pipelines' => $pipelines,
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
        'desk_counters' => $deskCounters,
    ]);
    return;
}

View::render('deals_list', [
    'title' => t('crm.deals.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('crm.deals.title'), 'current' => true],
    ]),
    'items' => $items,
    'total' => $result['total'],
    'q' => $q,
    'pipelineId' => $pipelineId,
    'stageId' => $stageId,
    'pipelines' => $pipelines,
    'responsibleRaw' => $responsibleRaw,
    'staff' => $staff,
    'canEdit' => Auth::can('crm.edit'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => BulkActions::consumeFlash(),
    'deskCounters' => $deskCounters,
    'deskPreset' => $deskPreset,
    'sources' => $sources,
    'source' => $source,
    'utmSource' => $utmSource,
    'utmMedium' => $utmMedium,
    'utmCampaign' => $utmCampaign,
    'amountMin' => $amountMin,
    'amountMax' => $amountMax,
    'createdFrom' => $createdFrom,
    'createdTo' => $createdTo,
    'activityBadges' => $badges,
    'deskEnabled' => CrmDesk::enabled(),
    'deskActivities' => CrmDesk::activities(),
    'deskUtm' => CrmDesk::utmFilters(),
    'deskInline' => false,
], 'layout', 'crm');
