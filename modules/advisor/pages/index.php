<?php
declare(strict_types=1);

$data = AdvisorCollector::build(['user_id' => (int)Auth::userId()]);

$tab = (string)($_GET['tab'] ?? '');
$hubTabs = ['measures', 'audit', 'access'];
$secOn = class_exists('ModuleManager', false) && ModuleManager::isEnabled('security');
if (!in_array($tab, ['attention', 'tips', 'changes'], true) && !in_array($tab, $hubTabs, true)) {
    $tab = 'attention';
}
if (in_array($tab, $hubTabs, true) && !$secOn) {
    $tab = 'attention';
}

$hubHtml = '';
$hubDenied = false;
if (in_array($tab, $hubTabs, true)) {
    $hub = EventBus::emit('advisor.hub', ['tab' => $tab, 'handled' => false, 'html' => '', 'json' => null]);
    if (!empty($hub['download']) && is_array($hub['download'])) {
        $dl = $hub['download'];
        header('Content-Type: ' . (string)($dl['content_type'] ?? 'text/plain; charset=utf-8'));
        header('Content-Disposition: attachment; filename="' . (string)($dl['filename'] ?? 'report.md') . '"');
        echo (string)($dl['body'] ?? '');

        return;
    }
    $hubDenied = !empty($hub['denied']);
    $hubHtml = (string)($hub['html'] ?? '');
    if (AgentHttp::wantsJson()) {
        if ($hubDenied) {
            AgentHttp::error(t('security.hub.need_view'), 403);
        }
        AgentHttp::emit(is_array($hub['json'] ?? null) ? $hub['json'] : ['ok' => true]);
    }
}
$period = AdvisorChangelog::period(
    (string)($_GET['period'] ?? '30'),
    (string)($_GET['from'] ?? ''),
    (string)($_GET['to'] ?? '')
);
$area = (string)($_GET['area'] ?? '');
if (!in_array($area, AdvisorChangelog::AREAS, true)) {
    $area = '';
}
$journal = AdvisorChangelog::journal($period['from'], $period['to'], $area);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'status' => $data['status'],
        'counts' => $data['counts'],
        'items' => $data['items'],
        'hidden' => $data['hidden'],
        'snoozed' => $data['snoozed'],
        'last_recalc' => $data['recalc_ts'],
        'health' => $data['health'],
        'health_checks' => $data['health_checks'],
        'coverage' => $data['coverage'],
        'changes' => [
            'period' => $period,
            'area' => $area,
            'counts' => $journal['counts'],
            'items' => $journal['items'],
        ],
    ]);
}

View::render('index', [
    'title' => t('advisor.menu.list'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('advisor.menu.list'), 'current' => true],
    ]),
    'adv' => $data,
    'tab' => $tab,
    'period' => $period,
    'area' => $area,
    'journal' => $journal,
    'message' => mb_substr((string)($_GET['msg'] ?? ''), 0, 300),
    'error' => mb_substr((string)($_GET['err'] ?? ''), 0, 300),
    'canManage' => Auth::can('advisor.manage'),
    'hubHtml' => $hubHtml,
    'hubDenied' => $hubDenied,
    'secOn' => $secOn,
], 'layout', 'advisor');
