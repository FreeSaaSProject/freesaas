<?php
declare(strict_types=1);

$hostId = max(0, (int)($_GET['host_id'] ?? $_POST['host_id'] ?? 0));
$json = AgentHttp::wantsJson();
$error = '';

if ($hostId < 1) {
    $opts = WebAnalyticsRepository::visibleHostOptions();
    $hostId = $opts !== [] ? (int)array_key_first($opts) : 0;
}
if ($hostId > 0 && !WebAnalyticsRepository::canSeeHost($hostId) && !Auth::can('webanalytics.admin')) {
    http_response_code(403);
    View::render('error', [
        'title' => t('webanalytics.menu.goals'),
        'message' => t('webanalytics.err.forbidden_host'),
    ]);
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && Auth::can('webanalytics.admin')) {
    $in = $_POST;
    if ($json) {
        $decoded = json_decode(request_raw_body(), true);
        if (is_array($decoded)) {
            $in = array_merge($in, $decoded);
        }
    }
    $action = (string)($in['action'] ?? '');
    try {
        if ($action === 'save_goal') {
            WebAnalyticsRepository::saveGoal($hostId, (string)($in['name'] ?? ''), !empty($in['enabled']) || !isset($in['enabled']));
        } elseif ($action === 'delete_goal') {
            WebAnalyticsRepository::deleteGoal((int)($in['id'] ?? 0));
        } else {
            throw new InvalidArgumentException('unknown_action');
        }
        if ($json) {
            AgentHttp::emit(['ok' => true, 'goals' => WebAnalyticsRepository::goals($hostId)]);
        }
        flash_set('ok', t('core.common.saved'));
        redirect('/webanalytics/goals?host_id=' . $hostId);
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($json) {
            AgentHttp::error($error, 400);
        }
    }
}

if ($json) {
    AgentHttp::emit([
        'ok' => true,
        'host_id' => $hostId,
        'goals' => $hostId > 0 ? WebAnalyticsRepository::goals($hostId) : [],
        'hosts' => WebAnalyticsRepository::visibleHostOptions($hostId),
    ]);
}

View::render('goals', [
    'title' => t('webanalytics.menu.goals'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('webanalytics.menu.dashboard'), 'href' => '/webanalytics'],
        ['label' => t('webanalytics.menu.goals'), 'current' => true],
    ]),
    'hostId' => $hostId,
    'hosts' => WebAnalyticsRepository::visibleHostOptions($hostId),
    'goals' => $hostId > 0 ? WebAnalyticsRepository::goals($hostId) : [],
    'canEdit' => Auth::can('webanalytics.admin'),
    'error' => $error,
], 'layout', 'webanalytics');
