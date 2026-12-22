<?php
declare(strict_types=1);

$cid = max(0, (int)($_GET['connection_id'] ?? 0));
$runs = OnecStateRepository::runs($cid, 100);
$names = [];
foreach (OnecConnectionsRepository::all() as $c) {
    $names[(int)$c['id']] = (string)$c['name'];
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'runs' => $runs]);

    return;
}

View::render('runs', [
    'title' => t('onec.runs.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('onec.title'), 'href' => '/onec'],
        ['label' => t('onec.runs.title'), 'current' => true],
    ]),
    'runs' => $runs,
    'names' => $names,
], 'layout', 'onec');
