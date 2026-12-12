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

$rawId = trim((string)(Router::param('id') ?? ''));
$isNew = $rawId === '' || $rawId === 'new';
$canEdit = Auth::can('terminals.edit');
$onecId = $isNew ? '' : rawurldecode($rawId);

$row = [
    'onec_id' => '',
    'client_id' => 0,
    'first_seen' => 0,
    'last_seen' => 0,
    'source' => 'manual',
    'client_name' => '',
    'client_tel' => '',
];
if (!$isNew) {
    $found = ClientOnecMapRepository::find($onecId);
    if ($found === null) {
        if ($wantsJson) {
            AgentHttp::error(t('terminals.onec_map.err.not_found'), 404);
            return;
        }
        http_response_code(404);
        View::render('error', [
            'title' => t('core.common.not_found'),
            'message' => t('terminals.onec_map.err.not_found'),
        ]);
        return;
    }
    $row = $found;
    $onecId = (string)$row['onec_id'];
}

$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = trim((string)($_POST['action'] ?? 'save'));
    if (!$canEdit) {
        if ($wantsJson) {
            AgentHttp::error(t('terminals.err.edit_forbidden'), 403);
            return;
        }
        $error = t('terminals.err.edit_forbidden');
    } elseif ($action === 'delete' && !$isNew) {
        ClientOnecMapRepository::delete($onecId);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'deleted' => $onecId]);
            return;
        }
        redirect('/terminals/onec-map');
        return;
    } else {
        try {
            $data = ClientOnecMapRepository::dataFromPost($_POST);
            $savedId = ClientOnecMapRepository::save($data, $isNew ? null : $onecId);
            $row = ClientOnecMapRepository::find($savedId) ?: array_merge($row, $data);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'onec_id' => $savedId, 'item' => $row]);
                return;
            }
            if ($isNew || $savedId !== $onecId) {
                redirect('/terminals/onec-map/' . rawurlencode($savedId) . '/edit?saved=1');
                return;
            }
            $message = t('core.common.saved');
            $onecId = $savedId;
        } catch (Throwable $e) {
            if ($wantsJson) {
                AgentHttp::error($e->getMessage(), 400);
                return;
            }
            $error = $e->getMessage();
            $row = array_merge($row, [
                'onec_id' => (string)($_POST['onec_id'] ?? $row['onec_id']),
                'client_id' => (int)($_POST['client_id'] ?? $row['client_id']),
                'source' => (string)($_POST['source'] ?? $row['source']),
            ]);
        }
    }
}

if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'item' => $row, 'is_new' => $isNew]);
    return;
}

if (isset($_GET['saved']) && $message === '') {
    $message = t('core.common.saved');
}

View::render('onec_map_edit', [
    'title' => $isNew
        ? t('terminals.onec_map.edit.title_new')
        : t('terminals.onec_map.edit.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('terminals.menu.onec_map'), 'href' => '/terminals/onec-map'],
        [
            'label' => $isNew ? t('terminals.onec_map.edit.heading_new') : $onecId,
            'current' => true,
        ],
    ]),
    'isNew' => $isNew,
    'row' => $row,
    'message' => $message,
    'error' => $error,
    'canEdit' => $canEdit,
], 'layout', 'terminals');
