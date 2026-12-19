<?php
declare(strict_types=1);

$biOn = ModuleManager::isEnabled('bi') && class_exists('BiPanel', false);
$year = (int)($_GET['year'] ?? date('Y'));
$month = (int)($_GET['month'] ?? date('n'));
$params = ['year' => $year, 'month' => $month];

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'bi' => $biOn,
        'params' => $params,
        'families' => $biOn ? ['video_absence_hours', 'video_ack_latency'] : [],
    ]);
    return;
}

View::render('analytics', [
    'title' => t('video.analytics.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('video.menu.analytics'), 'current' => true],
    ]),
    'biOn' => $biOn,
    'params' => $params,
], 'layout', 'video');
