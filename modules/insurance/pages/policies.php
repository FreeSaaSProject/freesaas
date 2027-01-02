<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$q = trim((string)($_GET['q'] ?? ''));
$kindId = (int)($_GET['kind_id'] ?? 0);
$invalid = (string)($_GET['invalid'] ?? '');
if (!in_array($invalid, ['', '0', '1'], true)) {
    $invalid = '';
}

$lq = ListQuery::resolve([
    'list_id' => 'insurance',
    'allowed' => InsurancePoliciesRepository::listSortMap(),
    'default' => 'id',
    'default_dir' => 'desc',
    'per_page' => 50,
]);
$filters = array_merge(['q' => $q, 'kind_id' => $kindId > 0 ? $kindId : '', 'invalid' => $invalid], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}
BulkActions::tryHandle('insurance', '/insurance', $filters);

$result = InsurancePoliciesRepository::list([
    'q' => $q,
    'kind_id' => $kindId,
    'invalid' => $invalid === '' ? null : $invalid,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]);

$kindIds = InsurancePoliciesRepository::usedKindIds();
if ($kindId > 0 && !in_array($kindId, $kindIds, true)) {
    $kindIds[] = $kindId;
}
$kindNames = InsuranceKindsRepository::names();
$kindOptions = [];
foreach ($kindIds as $id) {
    if (isset($kindNames[$id])) {
        $kindOptions[$id] = $kindNames[$id];
    }
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'filters' => ['q' => $q, 'kind_id' => $kindId ?: null, 'invalid' => $invalid === '' ? null : $invalid],
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
        'show_all' => $lq['show_all'],
    ]);
    return;
}

View::render('policies', [
    'title' => t('insurance.menu.policies'),
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'kindId' => $kindId,
    'invalid' => $invalid,
    'kindOptions' => $kindOptions,
    'canEdit' => Auth::can('insurance.edit'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => BulkActions::consumeFlash(),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('insurance.menu.policies'), 'current' => true],
    ]),
], 'layout', 'insurance');
