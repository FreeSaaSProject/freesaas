<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$sourceId = (int)($_GET['source_id'] ?? 0);
$status = trim((string)($_GET['status'] ?? ''));

$lq = ListQuery::resolve([
    'list_id' => 'intake_requests',
    'allowed' => IntakeRequestsRepository::listSortMap(),
    'default' => 'id',
    'default_dir' => 'desc',
    'per_page' => 50,
]);
$filters = array_merge(['source_id' => $sourceId > 0 ? $sourceId : '', 'status' => $status], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

$res = IntakeRequestsRepository::list([
    'source_id' => $sourceId,
    'status' => $status,
    'order' => $lq['order_sql'],
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
]);
$items = [];
foreach ($res['items'] as $r) {
    $payload = json_decode((string)($r['payload_json'] ?? ''), true);
    $payload = is_array($payload) ? $payload : [];
    $n = IntakeProcessor::normalize($payload);
    $items[] = [
        'id' => (int)$r['id'],
        'source_id' => (int)$r['source_id'],
        'source_code' => (string)($r['source_code'] ?? ''),
        'source_name' => (string)($r['source_name'] ?? ''),
        'status' => (string)$r['status'],
        'deal_id' => (int)$r['deal_id'],
        'client_id' => (int)$r['client_id'],
        'error' => (string)$r['error'],
        'created_at' => (int)$r['created_at'],
        'contact' => ['name' => $n['name'], 'phone' => $n['phone'], 'email' => $n['email']],
        'utm' => ['source' => $n['utm']['source'], 'medium' => $n['utm']['medium'], 'campaign' => $n['utm']['campaign']],
    ];
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $res['total'],
        'items' => $items,
        'filters' => ['source_id' => $sourceId, 'status' => $status],
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
    ]);
    return;
}

View::render('journal', [
    'title' => t('intake.menu.journal'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('intake.menu.journal'), 'current' => true],
    ]),
    'items' => $items,
    'total' => $res['total'],
    'sources' => IntakeSourcesRepository::names(),
    'sourceId' => $sourceId,
    'status' => $status,
    'canAdmin' => Auth::can('intake.admin'),
    'canDeals' => Auth::can('crm.view'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
], 'layout', 'intake');
