<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$q = trim((string)($_GET['q'] ?? ''));
$enabled = (string)($_GET['enabled'] ?? '1');
$tagId = (int)($_GET['tag_id'] ?? 0);

$hasKeys = ['has_inn', 'has_email', 'has_phone', 'has_website', 'has_address', 'has_contact', 'has_deals'];
$has = [];
foreach ($hasKeys as $hk) {
    $raw = (string)($_GET[$hk] ?? '');
    $has[$hk] = ($raw === '0' || $raw === '1') ? $raw : '';
}

$lq = ListQuery::resolve([
    'list_id' => 'crm_companies',
    'allowed' => CrmCompaniesRepository::listSortMap(),
    'default' => 'name',
    'default_dir' => 'asc',
    'per_page' => 50,
]);

$filters = array_merge(
    ['q' => $q, 'enabled' => $enabled, 'tag_id' => $tagId],
    $has,
    $lq['query']
);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

BulkActions::tryHandle('crm_companies', '/crm/companies', $filters);

$listOpts = array_merge([
    'q' => $q,
    'enabled' => $enabled,
    'tag_id' => $tagId > 0 ? $tagId : null,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
], $has);

$result = CrmCompaniesRepository::list($listOpts);

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'filters' => array_merge(['q' => $q, 'enabled' => $enabled, 'tag_id' => $tagId], $has),
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
    ]);
    return;
}

View::render('companies_list', [
    'title' => t('crm.companies.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('crm.companies.title'), 'current' => true],
    ]),
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'enabled' => $enabled,
    'tagId' => $tagId,
    'tags' => CrmCompanyTagsRepository::names(false),
    'has' => $has,
    'canEdit' => Auth::can('crm.edit'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => BulkActions::consumeFlash(),
], 'layout', 'crm');
