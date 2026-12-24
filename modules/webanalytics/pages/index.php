<?php
declare(strict_types=1);

if (!WebAnalyticsRepository::ready()) {
    View::render('error', [
        'title' => t('webanalytics.menu.dashboard'),
        'message' => t('webanalytics.schema_missing'),
    ]);
    return;
}

$hostId = max(0, (int)($_GET['id_host'] ?? $_GET['host_id'] ?? 0));
$year = (int)($_GET['year'] ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));
$grain = strtolower(trim((string)($_GET['grain'] ?? 'month')));
if ($grain !== 'year') {
    $grain = 'month';
}
$options = WebAnalyticsRepository::visibleHostOptions($hostId > 0 ? $hostId : null);
if ($hostId > 0 && !WebAnalyticsRepository::canSeeHost($hostId)) {
    http_response_code(403);
    View::render('error', [
        'title' => t('webanalytics.menu.dashboard'),
        'message' => t('webanalytics.err.forbidden_host'),
    ]);
    return;
}
if ($hostId < 1 && $options !== []) {
    $hostId = (int)array_key_first($options);
}

$bind = $hostId > 0 ? WebAnalyticsRepository::hostBinding($hostId) : null;
$uniquesOn = $bind !== null && (int)$bind['uniques_enabled'] === 1;
$family = $uniquesOn ? 'webanalytics_overview_uniques' : 'webanalytics_overview';
$params = [
    'year' => $year,
    'month' => $month,
    'grain' => $grain,
    'id_host' => $hostId,
];

if (AgentHttp::wantsJson()) {
    $report = null;
    $err = '';
    try {
        $report = BiPanel::run($family, $params, ['skip_acl' => true]);
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
    AgentHttp::emit([
        'ok' => $err === '',
        'host_id' => $hostId,
        'params' => $params,
        'uniques_enabled' => $uniquesOn,
        'hosts' => $options,
        'report' => $report,
        'error' => $err,
    ]);
}

View::render('dashboard', [
    'title' => t('webanalytics.menu.dashboard'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('webanalytics.menu.dashboard'), 'current' => true],
    ]),
    'hostId' => $hostId,
    'options' => $options,
    'year' => $year,
    'month' => $month,
    'grain' => $grain,
    'params' => $params,
    'uniquesOn' => $uniquesOn,
    'family' => $family,
    'geoip' => WebAnalyticsGeoip::available(),
], 'layout', 'webanalytics');
