<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (!ClientOnecMapRepository::tableReady()) {
    if ($wantsJson) {
        AgentHttp::error(t('terminals.onec_map.err.missing'), 404);
        return;
    }
    http_response_code(404);
    View::render('error', ['title' => t('core.common.not_found'), 'message' => t('terminals.onec_map.err.missing')]);
    return;
}

$day = trim((string)($_GET['day'] ?? ''));
$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$ticketTypeId = max(0, (int)($_GET['ticket_type_id'] ?? 0));
$productId = max(0, (int)($_GET['product_id'] ?? 0));
if ($day === '' && $from === '' && $to === '' && $q === '') {
    $day = date('Y-m-d');
}

$lq = ListQuery::resolve([
    'list_id' => 'terminals_onec_map',
    'allowed' => ClientOnecMapRepository::listSortMap(),
    'default' => 'dtstart',
    'default_dir' => 'desc',
    'per_page' => 50,
]);
$filters = array_merge([
    'day' => $day,
    'from' => $from,
    'to' => $to,
    'q' => $q,
    'ticket_type_id' => $ticketTypeId > 0 ? (string)$ticketTypeId : '',
    'product_id' => $productId > 0 ? (string)$productId : '',
], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}
BulkActions::tryHandle('terminals_onec_map', '/terminals/onec-map', $filters);

$periodOpts = ['day' => $day, 'from' => $from, 'to' => $to];
$result = ClientOnecMapRepository::listVisitsWithServices([
    'day' => $day,
    'from' => $from,
    'to' => $to,
    'q' => $q,
    'ticket_type_id' => $ticketTypeId,
    'product_id' => $productId,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]);
$ticketOptions = ClientOnecMapRepository::ticketTypeFilterOptions($periodOpts, $ticketTypeId);
$productOptions = ClientOnecMapRepository::productFilterOptions($periodOpts, $productId);

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'filters' => [
            'day' => $day,
            'from' => $from,
            'to' => $to,
            'q' => $q,
            'ticket_type_id' => $ticketTypeId,
            'product_id' => $productId,
        ],
    ]);
    return;
}

View::render('onec_map_list', [
    'title' => t('terminals.menu.onec_map'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('terminals.menu.onec_map'), 'current' => true],
    ]),
    'items' => $result['items'],
    'total' => $result['total'],
    'day' => $day,
    'from' => $from,
    'to' => $to,
    'q' => $q,
    'ticketTypeId' => $ticketTypeId,
    'productId' => $productId,
    'ticketOptions' => $ticketOptions,
    'productOptions' => $productOptions,
    'canEdit' => Auth::can('terminals.edit'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => BulkActions::consumeFlash(),
    'purgeDays' => class_exists('TerminalsConfig', false)
        ? TerminalsConfig::int('onec_map_purge_days', 3)
        : 3,
], 'layout', 'terminals');
