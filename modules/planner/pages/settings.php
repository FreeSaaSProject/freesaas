<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$error = '';
if ($isPost) {
    $in = $_POST;
    if ($in === []) {
        $body = json_decode(request_raw_body(), true);
        $in = is_array($body) ? $body : [];
    }
    try {
        PlannerConfig::save($in);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'settings' => PlannerConfig::values()]);
            return;
        }
        flash_set('ok', t('planner.settings.saved'));
        redirect('/planner/settings');
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
            return;
        }
    }
}
if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'settings' => PlannerConfig::values()]);
    return;
}
View::render('settings', [
    'title' => t('planner.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('planner.menu.index'), 'href' => '/planner'],
        ['label' => t('planner.settings.title'), 'current' => true],
    ]),
    'values' => PlannerConfig::values(),
    'error' => $error,
    'flash' => flash_take(),
], 'layout', 'planner');
