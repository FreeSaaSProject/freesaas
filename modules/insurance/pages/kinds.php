<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$q = trim((string)($_GET['q'] ?? ''));
$enabled = (string)($_GET['enabled'] ?? '');
if (!in_array($enabled, ['', '0', '1'], true)) {
    $enabled = '';
}
$lq = ListQuery::resolve([
    'list_id' => 'insurance_kinds',
    'allowed' => InsuranceKindsRepository::listSortMap(),
    'default' => 'title',
    'default_dir' => 'asc',
    'per_page' => 50,
]);
$filters = array_merge(['q' => $q, 'enabled' => $enabled], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}
BulkActions::tryHandle('insurance_kinds', '/insurance/kinds', $filters);
$result = InsuranceKindsRepository::list([
    'q' => $q,
    'enabled' => $enabled === '' ? null : $enabled,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]);
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'total' => $result['total'], 'items' => $result['items'], 'page' => $lq['page']]);
    return;
}
View::render('kinds', [
    'title' => t('insurance.menu.kinds'),
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'enabled' => $enabled,
    'agreements' => InsuranceAgreementsRepository::names(),
    'canEdit' => Auth::can('insurance.edit'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => BulkActions::consumeFlash(),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('insurance.menu.kinds'), 'current' => true],
    ]),
], 'layout', 'insurance');
