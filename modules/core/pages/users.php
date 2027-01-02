<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$path = '/users';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'toggle_user') {
            UsersRepository::setEnabled(
                (int)($_POST['id'] ?? 0),
                !empty($_POST['enabled'])
            );
            if ($wantsJson) {
                AgentHttp::emit([
                    'ok' => true,
                    'id' => (int)($_POST['id'] ?? 0),
                    'enabled' => !empty($_POST['enabled']),
                ]);
            }
        }
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
        }
        // fall through — same pattern as catalog browse
    }
    if ($wantsJson) {
        AgentHttp::error('unknown action', 400);
    }
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    redirect($path . ($qs !== '' ? '?' . $qs : ''));
    return;
}

$q = trim((string)($_GET['q'] ?? ''));
$enabled = (string)($_GET['enabled'] ?? '1');
if (!in_array($enabled, ['', '0', '1'], true)) {
    $enabled = '1';
}
$statusId = (int)($_GET['status_id'] ?? 0);

$sortMap = UsersRepository::listSortMap();
$lq = ListQuery::resolve([
    'list_id' => 'users',
    'allowed' => $sortMap,
    'default' => isset($sortMap['num']) ? 'num' : 'name',
    'default_dir' => 'asc',
    'per_page' => 50,
]);

$listOpts = [
    'q' => $q,
    'enabled' => $enabled === '' ? null : $enabled,
    'status_id' => $statusId > 0 ? $statusId : null,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
];
$query = EventBus::emit('core.users.list.query', [
    'opts' => $listOpts,
    'get' => $_GET,
    'filters' => [],
    'filters_html' => '',
]);
if (is_array($query)) {
    if (isset($query['opts']) && is_array($query['opts'])) {
        $listOpts = $query['opts'];
    }
}
$extraFilters = is_array($query) ? (array)($query['filters'] ?? []) : [];
$filtersHtml = is_array($query) ? (string)($query['filters_html'] ?? '') : '';

$result = UsersRepository::list($listOpts);

$filters = array_merge([
    'q' => $q,
    'enabled' => $enabled,
    'status_id' => $statusId > 0 ? $statusId : '',
], $extraFilters, $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

$list = EventBus::emit('core.users.list', [
    'items' => $result['items'],
    'extra_columns' => [],
]);
$items = is_array($list) && isset($list['items']) && is_array($list['items'])
    ? $list['items']
    : $result['items'];
$extraColumns = is_array($list) && isset($list['extra_columns']) && is_array($list['extra_columns'])
    ? $list['extra_columns']
    : [];

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => UsersRepository::listForAgent($items),
        'filters' => array_merge([
            'q' => $q,
            'enabled' => $enabled,
            'status_id' => $statusId > 0 ? $statusId : null,
        ], $extraFilters),
        'statuses' => UsersRepository::statusNames(),
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
        'show_all' => $lq['show_all'],
    ]);
}

View::render('users', [
    'title' => t('core.menu.users'),
    'items' => $items,
    'total' => $result['total'],
    'q' => $q,
    'enabled' => $enabled,
    'statusId' => $statusId,
    'statuses' => UsersRepository::statusNames(),
    'extraColumns' => $extraColumns,
    'filtersHtml' => $filtersHtml,
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('core.menu.users'), 'current' => true],
    ]),
]);
