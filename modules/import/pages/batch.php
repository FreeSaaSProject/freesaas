<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$id = (int)(Router::param('id') ?? 0);
$row = ImportBatchesRepository::find($id);
if ($row === null) {
    if ($wantsJson) {
        AgentHttp::error(t('import.batch.not_found'), 404);
        return;
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('import.batch.not_found'),
    ]);
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'rollback' && Auth::can('import.manage')) {
        $report = ImportApply::rollback($id);
        if ($wantsJson) {
            if (empty($report['ok'])) {
                AgentHttp::error((string)($report['error'] ?? 'rollback failed'), 400, $report);
                return;
            }
            AgentHttp::emit($report);
            return;
        }
        if (!empty($report['ok'])) {
            redirect('/import/batches/' . $id . '?rolled_back=1');
            return;
        }
    }
}

$items = ImportBatchesRepository::items($id);
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'batch' => $row,
        'items' => $items,
    ]);
    return;
}

View::render('batch', [
    'title' => t('import.batch.title', ['id' => (string)$id]),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('import.menu.list'), 'href' => '/import'],
        ['label' => '#' . $id, 'current' => true],
    ]),
    'row' => $row,
    'items' => $items,
    'rolled_back' => isset($_GET['rolled_back']),
], 'layout', 'import');
