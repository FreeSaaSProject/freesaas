<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$path = '/social/backlog';
$listId = 'social_backlog';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'create' && Auth::can('social.edit')) {
        $id = SocialMaterialsRepository::create([
            'title' => (string)($_POST['title'] ?? ''),
            'description' => (string)($_POST['description'] ?? ''),
            'summary' => (string)($_POST['summary'] ?? ''),
            'sources' => (string)($_POST['sources'] ?? ''),
            'author_name' => (string)($_POST['author_name'] ?? ''),
            'status' => 'idea',
            'editorial_status' => 'unreviewed',
        ]);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'material' => SocialMaterialsRepository::find($id)]);
        }
        flash('ok', t('social.flash.created'));
        redirect('/social/materials/' . $id);
    }
}

$q = trim((string)($_GET['q'] ?? ''));
$used = (string)($_GET['used'] ?? '');
if (!in_array($used, ['', '0', '1'], true)) {
    $used = '';
}
$status = trim((string)($_GET['status'] ?? ''));
if ($status !== '' && !in_array($status, SocialMaterialsRepository::STATUSES, true)) {
    $status = '';
}
$editorial = trim((string)($_GET['editorial_status'] ?? ''));
if ($editorial !== '' && !in_array($editorial, SocialMaterialsRepository::EDITORIAL_STATUSES, true)) {
    $editorial = '';
}

$lq = ListQuery::resolve([
    'list_id' => $listId,
    'allowed' => SocialMaterialsRepository::listSortMap(),
    'default' => 'created',
    'default_dir' => 'desc',
    'per_page' => 50,
]);

$filters = array_merge([
    'q' => $q,
    'used' => $used,
    'status' => $status,
    'editorial_status' => $editorial,
], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

BulkActions::tryHandle($listId, $path, $filters);

$list = SocialMaterialsRepository::list([
    'backlog' => $status === '',
    'status' => $status,
    'editorial_status' => $editorial,
    'used' => $used,
    'q' => $q,
    'order' => $lq['order_sql'],
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
]);

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'items' => $list['items'],
        'total' => $list['total'],
        'filters' => [
            'q' => $q,
            'used' => $used,
            'status' => $status !== '' ? $status : null,
            'editorial_status' => $editorial !== '' ? $editorial : null,
        ],
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
        'show_all' => $lq['show_all'],
        'sort' => $lq['sort'],
        'dir' => $lq['dir'],
    ]);
}

View::render('backlog', [
    'title' => t('social.backlog.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.backlog'), 'current' => true],
    ]),
    'items' => $list['items'],
    'total' => $list['total'],
    'q' => $q,
    'used' => $used,
    'status' => $status,
    'editorial_status' => $editorial,
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'path' => $path,
    'listId' => $listId,
    'canEdit' => Auth::can('social.edit'),
    'bulkFlash' => BulkActions::consumeFlash(),
], 'layout', 'social');
