<?php
declare(strict_types=1);

$dateFrom = SecurityEventsRepository::normalizeYmd((string)($_GET['date_from'] ?? ''));
$dateTo = SecurityEventsRepository::normalizeYmd((string)($_GET['date_to'] ?? ''));
if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
    [$dateFrom, $dateTo] = [$dateTo, $dateFrom];
}
$userId = max(0, (int)($_GET['user_id'] ?? 0));
$type = trim((string)($_GET['type'] ?? ''));
$severity = (string)($_GET['severity'] ?? '');
$severity = in_array($severity, ['info', 'warn', 'alert'], true) ? $severity : '';

$lq = ListQuery::resolve([
    'list_id' => 'security_events',
    'allowed' => ['dt' => 'created_at', 'type' => 'type', 'sev' => 'severity'],
    'default' => 'dt',
    'default_dir' => 'desc',
    'per_page' => 50,
]);

$filters = [
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'user_id' => $userId > 0 ? $userId : '',
    'type' => $type,
    'severity' => $severity,
];

$data = SecurityEventsRepository::list($filters, [
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order_sql' => $lq['order_sql'],
]);
$summary = SecurityEventsRepository::summary(7);
$posture = SecurityPosture::items();

$values = SecurityEventsRepository::filterValues($filters);
$userIds = $values['user_ids'];
foreach ($data['items'] as $it) {
    $userIds[] = (int)$it['user_id'];
}
$staffOptions = UsersRepository::staffFilterOptions($values['user_ids'], $userId);
$staffNames = UsersRepository::staffFilterOptions($userIds, 0);
$types = $values['types'];
if ($type !== '' && !in_array($type, $types, true)) {
    $types[] = $type;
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
        'summary_7d' => $summary,
        'posture' => array_map(static function (array $p): array {
            unset($p['hint']);

            return $p;
        }, $posture),
        'filters' => $filters,
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
        'retention_days' => SecurityEventsRepository::retentionDays(),
    ]);
    return;
}

View::render('events', [
    'title' => t('security.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('security.menu.events'), 'current' => true],
    ]),
    'items' => $data['items'],
    'total' => $data['total'],
    'summary' => $summary,
    'posture' => $posture,
    'staffOptions' => $staffOptions,
    'staffNames' => $staffNames,
    'types' => $types,
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'userId' => $userId,
    'type' => $type,
    'severity' => $severity,
    'tableReady' => SecurityEventsRepository::tableReady(),
    'retentionDays' => SecurityEventsRepository::retentionDays(),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
], 'layout', 'security');
