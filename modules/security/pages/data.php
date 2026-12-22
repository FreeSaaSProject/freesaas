<?php
declare(strict_types=1);

$coverage = DataMap::coverage();
$undeclared = DataMap::undeclared();
$keys = DataMap::keys();
ksort($keys);

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'coverage' => $coverage,
        'undeclared_columns' => $undeclared,
        'declared_keys' => $keys,
    ]);

    return;
}

View::render('data', [
    'title' => t('security.data.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('security.menu.events'), 'href' => '/security'],
        ['label' => t('security.data.title'), 'current' => true],
    ]),
    'coverage' => $coverage,
    'undeclared' => $undeclared,
    'keys' => $keys,
], 'layout', 'security');
