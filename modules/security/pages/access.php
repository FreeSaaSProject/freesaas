<?php
declare(strict_types=1);

$days = max(1, min(365, (int)($_GET['days'] ?? 30)));
$data = SecurityAccess::build($days);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true] + $data);

    return;
}

View::render('access', [
    'title' => t('security.access.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('security.menu.events'), 'href' => '/security'],
        ['label' => t('security.access.title'), 'current' => true],
    ]),
    'sections' => $data['sections'],
    'exports' => $data['exports'],
    'days' => $days,
], 'layout', 'security');
