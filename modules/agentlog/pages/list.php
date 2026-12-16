<?php
declare(strict_types=1);

$today = date('Y-m-d');
$dateFrom = AgentlogRepository::normalizeYmd((string)($_GET['date_from'] ?? ''));
$dateTo = AgentlogRepository::normalizeYmd((string)($_GET['date_to'] ?? ''));
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}
$userId = max(0, (int)($_GET['user_id'] ?? 0));
$agent = trim((string)($_GET['agent'] ?? ''));
$side = (string)($_GET['side_effect'] ?? '');
$side = ($side === 'read' || $side === 'write') ? $side : '';

$lq = ListQuery::resolve([
    'list_id' => 'agentlog',
    'allowed' => ['dt' => 'created_at', 'op' => 'op_id', 'dur' => 'duration_ms'],
    'default' => 'dt',
    'default_dir' => 'desc',
    'per_page' => 50,
]);

$filters = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'user_id' => $userId > 0 ? $userId : '',
    'agent' => $agent,
    'side_effect' => $side,
];

$data = AgentlogRepository::list($filters, [
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order_sql' => $lq['order_sql'],
]);
$summary = AgentlogRepository::staffSummary($filters);

$values = AgentlogRepository::filterValues($filters);
$userIds = $values['user_ids'];
foreach ($summary as $s) {
    $userIds[] = (int)$s['user_id'];
}
foreach ($data['items'] as $it) {
    $userIds[] = (int)$it['user_id'];
}
$staffOptions = UsersRepository::staffFilterOptions($values['user_ids'], $userId);
$staffNames = UsersRepository::staffFilterOptions($userIds, 0);
$agents = $values['agents'];
if ($agent !== '' && !in_array($agent, $agents, true)) {
    $agents[] = $agent;
}

if (AgentHttp::wantsJson()) {
    foreach ($data['items'] as &$it) {
        $it['user_name'] = $staffNames[(int)$it['user_id']] ?? '';
    }
    unset($it);
    AgentHttp::emit([
        'ok' => true,
        'total' => $data['total'],
        'items' => $data['items'],
        'summary' => $summary,
        'filters' => $filters,
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
    ]);
    return;
}

View::render('list', [
    'title' => t('agentlog.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('agentlog.menu.list'), 'current' => true],
    ]),
    'items' => $data['items'],
    'total' => $data['total'],
    'summary' => $summary,
    'staffOptions' => $staffOptions,
    'staffNames' => $staffNames,
    'agents' => $agents,
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'userId' => $userId,
    'agent' => $agent,
    'side' => $side,
    'today' => $today,
    'tableReady' => AgentlogRepository::tableReady(),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
], 'layout', 'agentlog');
