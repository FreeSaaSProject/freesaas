<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
if (!CrmDesk::activities()) {
    if ($wantsJson) {
        AgentHttp::error(t('crm.activities.err.disabled'), 404);
        return;
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('crm.activities.err.disabled'),
    ], 'error', 'core');
    return;
}

$responsibleRaw = array_key_exists('responsible', $_GET)
    ? trim((string)$_GET['responsible'])
    : 'me';
$responsibleId = CrmUi::responsibleFilter($responsibleRaw);
$status = trim((string)($_GET['status'] ?? 'open'));
if (!in_array($status, ['open', 'done', 'all'], true)) {
    $status = 'open';
}
$when = trim((string)($_GET['when'] ?? ''));
if (!in_array($when, ['overdue', 'today', 'upcoming', ''], true)) {
    $when = '';
}
$kind = strtolower(trim((string)($_GET['kind'] ?? '')));
if ($kind !== '' && !in_array($kind, CrmActivitiesRepository::KINDS, true)) {
    $kind = '';
}

$lq = ListQuery::resolve([
    'list_id' => 'crm_activities',
    'allowed' => CrmActivitiesRepository::listSortMap(),
    'default' => 'due_at',
    'default_dir' => 'asc',
    'per_page' => 50,
]);
$filters = array_merge([
    'responsible' => $responsibleRaw,
    'status' => $status === 'open' ? '' : $status,
    'when' => $when,
    'kind' => $kind,
], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!Auth::can('crm.edit')) {
            throw new RuntimeException(t('core.common.forbidden'));
        }
        $action = (string)($_POST['action'] ?? '');
        $activityId = (int)($_POST['activity_id'] ?? 0);
        $row = CrmActivitiesRepository::find($activityId);
        if ($row === null) {
            throw new InvalidArgumentException(t('core.common.not_found'));
        }
        $out = ['ok' => true, 'action' => $action, 'activity_id' => $activityId];
        if ($action === 'complete_activity') {
            CrmActivitiesRepository::complete($activityId);
            $message = t('crm.flash.activity_done');
        } elseif ($action === 'delete_activity') {
            CrmActivitiesRepository::delete($activityId);
            $message = t('crm.flash.activity_deleted');
        } else {
            throw new InvalidArgumentException(t('crm.err.unknown_action'));
        }
        if ($wantsJson) {
            AgentHttp::emit($out);
            return;
        }
        flash_set('ok', $message);
        redirect(ListQuery::url('/crm/activities', $filters, []));
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        flash_set('warn', $e->getMessage());
        redirect(ListQuery::url('/crm/activities', $filters, []));
    }
}

$staff = class_exists('UsersRepository')
    ? UsersRepository::staffFilterOptions(CrmActivitiesRepository::distinctResponsibleUserIds(), $responsibleId)
    : [];
$showResponsibleFilter = count($staff) > 1;

$result = CrmActivitiesRepository::list([
    'responsible_user_id' => $responsibleId,
    'status' => $status,
    'when' => $when,
    'kind' => $kind,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]);
$items = CrmUi::withResponsibleNames($result['items']);

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $items,
        'filters' => [
            'responsible' => $responsibleRaw,
            'responsible_user_id' => $responsibleId,
            'status' => $status,
            'when' => $when,
            'kind' => $kind,
        ],
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
    ]);
    return;
}

View::render('activities_list', [
    'title' => t('crm.menu.activities'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('crm.menu.activities'), 'current' => true],
    ]),
    'items' => $items,
    'total' => $result['total'],
    'responsibleRaw' => $responsibleRaw,
    'staff' => $staff,
    'showResponsibleFilter' => $showResponsibleFilter,
    'status' => $status,
    'when' => $when,
    'kind' => $kind,
    'canEdit' => Auth::can('crm.edit'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
], 'layout', 'crm');
