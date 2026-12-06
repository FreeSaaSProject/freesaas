<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$source = trim((string)($_GET['source'] ?? ''));
$status = trim((string)($_GET['status'] ?? ''));
$q = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 50;
$offset = ($page - 1) * $limit;

$result = ImportBatchesRepository::list([
    'source' => $source,
    'status' => $status,
    'q' => $q,
    'limit' => $limit,
    'offset' => $offset,
]);

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'items' => $result['items'],
        'total' => $result['total'],
        'page' => $page,
        'limit' => $limit,
    ]);
    return;
}

View::render('list', [
    'title' => t('import.list.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('import.menu.list'), 'current' => true],
    ]),
    'items' => $result['items'],
    'total' => $result['total'],
    'source' => $source,
    'status' => $status,
    'q' => $q,
    'page' => $page,
    'limit' => $limit,
], 'layout', 'import');
