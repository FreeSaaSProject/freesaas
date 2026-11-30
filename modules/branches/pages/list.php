<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

$q = trim((string)($_GET['q'] ?? ''));
$enabled = isset($_GET['enabled']) ? trim((string)$_GET['enabled']) : '';

$lq = ListQuery::resolve([
    'list_id' => 'branches',
    'allowed' => BranchesRepository::listSortMap(),
    'default' => 'num',
    'default_dir' => 'asc',
    'per_page' => 50,
]);

$filters = array_merge([
    'q' => $q,
    'enabled' => $enabled,
], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

BulkActions::tryHandle('branches', '/branches', $filters);

$result = BranchesRepository::list([
    'q' => $q,
    'enabled' => $enabled !== '' ? (int)$enabled : null,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]);

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'active_branch_id' => BranchContext::currentBranchId(),
        'filters' => ['q' => $q, 'enabled' => $enabled],
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
        'show_all' => $lq['show_all'],
    ]);
    return;
}

$bulkFlash = BulkActions::consumeFlash();

View::render('list', [
    'title' => t('branches.menu.list'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('branches.menu.list'), 'current' => true],
    ]),
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'enabled' => $enabled,
    'priceLabels' => BranchesRepository::priceFieldOptions(),
    'canEdit' => Auth::can('branches.edit'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => $bulkFlash,
], 'layout', 'branches');
