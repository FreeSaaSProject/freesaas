<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$q = trim((string)($_GET['q'] ?? ''));
$gap = (string)($_GET['not_by_policy'] ?? '');
if (!in_array($gap, ['', '0', '1'], true)) {
    $gap = '';
}
$lq = ListQuery::resolve([
    'list_id' => 'insurance_visits',
    'allowed' => InsuranceVisitsRepository::listSortMap(),
    'default' => 'dt',
    'default_dir' => 'desc',
    'per_page' => 50,
]);
$filters = array_merge(['q' => $q, 'not_by_policy' => $gap], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}
$result = InsuranceVisitsRepository::list([
    'q' => $q,
    'not_by_policy' => $gap === '' ? null : $gap,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]);
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'total' => $result['total'], 'items' => $result['items'], 'page' => $lq['page']]);
    return;
}
View::render('visits', [
    'title' => t('insurance.menu.visits'),
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'gap' => $gap,
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('insurance.menu.visits'), 'current' => true],
    ]),
], 'layout', 'insurance');
