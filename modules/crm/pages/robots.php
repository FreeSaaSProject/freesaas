<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$flagOn = CrmDesk::robots();
$message = '';
$error = '';
$editId = (int)($_GET['edit'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $action = (string)($_POST['action'] ?? '');
        $id = (int)($_POST['id'] ?? 0);
        $out = ['ok' => true, 'action' => $action];
        if ($action === 'create') {
            $out['id'] = CrmRobotsRepository::create($_POST);
            $message = t('crm.robots.flash.saved');
        } elseif ($action === 'update') {
            CrmRobotsRepository::update($id, $_POST);
            $out['id'] = $id;
            $message = t('crm.robots.flash.saved');
        } elseif ($action === 'toggle') {
            $row = CrmRobotsRepository::find($id);
            if ($row === null) {
                throw new InvalidArgumentException(t('crm.robots.err.not_found'));
            }
            CrmRobotsRepository::update($id, array_merge($row['config'], [
                'stage_id' => (int)$row['stage_id'],
                'action_kind' => (string)$row['action_kind'],
                'enabled' => (int)$row['enabled'] === 1 ? 0 : 1,
                'activity_kind' => $row['config']['activity_kind'] ?? 'task',
            ]));
            $out['id'] = $id;
            $message = t('crm.robots.flash.saved');
        } elseif ($action === 'delete') {
            CrmRobotsRepository::delete($id);
            $out['id'] = $id;
            $message = t('crm.robots.flash.deleted');
        } else {
            throw new InvalidArgumentException(t('crm.err.unknown_action'));
        }
        if ($wantsJson) {
            AgentHttp::emit($out);
            return;
        }
        flash_set('ok', $message);
        redirect('/crm/robots');
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
            return;
        }
    }
}

$flash = flash_take();
if ($flash !== null && $message === '' && $error === '') {
    $message = (string)$flash['message'];
}

$stageOptions = [];
foreach (CrmPipelinesRepository::listPipelines(true) as $p) {
    foreach (CrmPipelinesRepository::listStages((int)$p['id'], true) as $s) {
        $stageOptions[(int)$s['id']] = (string)$p['name'] . ' · ' . (string)$s['name'];
    }
}
$items = CrmRobotsRepository::list();

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'enabled' => $flagOn,
        'kinds' => CrmRobotsRepository::KINDS,
        'stages' => $stageOptions,
        'items' => array_map(static function (array $r): array {
            unset($r['config_json']);

            return $r;
        }, $items),
    ]);
    return;
}

$edit = $editId > 0 ? CrmRobotsRepository::find($editId) : null;

View::render('robots', [
    'title' => t('crm.robots.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('crm.deals.title'), 'href' => '/crm/deals'],
        ['label' => t('crm.robots.title'), 'current' => true],
    ]),
    'items' => $items,
    'edit' => $edit,
    'stageOptions' => $stageOptions,
    'flagOn' => $flagOn,
    'activityKinds' => CrmActivitiesRepository::KINDS,
    'schemaReady' => CrmRobotsRepository::tableReady(),
    'message' => $message,
    'error' => $error,
], 'layout', 'crm');
