<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$unmarked = !empty($_GET['unmarked']) ? 1 : 0;
$q = trim((string)($_GET['q'] ?? ''));
$result = isset($_GET['result']) && $_GET['result'] !== '' ? (int)$_GET['result'] : -1;
// Period: an inclusive date range; the old single `day` stays as a one-day range.
$isDate = static function (string $v): bool {
    return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
};
$day = trim((string)($_GET['day'] ?? ''));
$dateFrom = trim((string)($_GET['date_from'] ?? ''));
$dateTo = trim((string)($_GET['date_to'] ?? ''));
if ($isDate($day) && $dateFrom === '' && $dateTo === '') {
    $dateFrom = $dateTo = $day;
}
$dateFrom = $isDate($dateFrom) ? $dateFrom : '';
$dateTo = $isDate($dateTo) ? $dateTo : '';
$dayStart = $dateFrom !== '' ? (int)strtotime($dateFrom . ' 00:00:00') : 0;
$dayEnd = $dateTo !== '' ? (int)strtotime($dateTo . ' 23:59:59') : 0;

$lq = ListQuery::resolve([
    'list_id' => 'acquisition_calls',
    'allowed' => ['dt' => 'DT_CALL', 'id' => 'ID'],
    'default' => 'dt',
    'default_dir' => 'desc',
    'per_page' => 50,
]);

$opts = [
    'q' => $q,
    'unmarked' => $unmarked,
    'day_start' => $dayStart,
    'day_end' => $dayEnd,
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
];
if ($result >= 0) {
    $opts['result'] = $result;
}

$data = CallsRepository::list($opts);
$filters = [
    'q' => $q,
    'unmarked' => $unmarked ? '1' : '',
    'result' => $result >= 0 ? (string)$result : '',
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
];

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $data['total'],
        'items' => $data['items'],
        'filters' => $filters,
        'results' => CallsRepository::resultLabels(),
        'kinds' => CallsRepository::kindLabels(),
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
    ]);
    return;
}

View::render('calls_list', [
    'title' => t('acquisition.calls.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('acquisition.calls.title'), 'current' => true],
    ]),
    'items' => $data['items'],
    'total' => $data['total'],
    'q' => $q,
    'unmarked' => $unmarked,
    'result' => $result,
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'resultLabels' => CallsRepository::resultLabels(),
    'kindLabels' => CallsRepository::kindLabels(),
    'canEdit' => Auth::can('acquisition.edit'),
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
], 'layout', 'acquisition');
