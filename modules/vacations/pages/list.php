<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

$q = trim((string)($_GET['q'] ?? ''));
$userId = (int)($_GET['user_id'] ?? 0);
$sign = (int)($_GET['sign'] ?? 0);
$idType = (int)($_GET['id_type'] ?? 0);
$direction = (int)($_GET['direction'] ?? 0);
$yearRaw = $_GET['year'] ?? null;
$monthRaw = $_GET['month'] ?? null;

$canSeeOthers = VacationsRepository::canSeeOthers();
$scopeUserId = $canSeeOthers ? 0 : Auth::userId();
$showUserOnly = !$canSeeOthers;

if (!$canSeeOthers) {
    $userId = Auth::userId();
}

// Defaults like oper: non-privileged → current year; privileged → all years until chosen.
if ($yearRaw === null) {
    $year = $canSeeOthers ? 0 : (int)date('Y');
} elseif ($yearRaw === '' || $yearRaw === 'all') {
    $year = 0;
} else {
    $year = (int)$yearRaw;
}
if ($monthRaw === null || $monthRaw === '' || $monthRaw === 'all') {
    $month = 0;
} else {
    $month = (int)$monthRaw;
}
if ($month < 1 || $month > 12) {
    $month = 0;
}

$lq = ListQuery::resolve([
    'list_id' => 'vacations',
    'allowed' => VacationsRepository::listSortMap(),
    'default' => 'start',
    'default_dir' => 'desc',
    'per_page' => 50,
]);

$filters = array_merge([
    'q' => $q,
    'user_id' => $userId > 0 ? (string)$userId : '',
    'sign' => $sign > 0 ? (string)$sign : '',
    'id_type' => $idType > 0 ? (string)$idType : '',
    'direction' => $direction !== 0 ? (string)$direction : '',
    'year' => $year > 0 ? (string)$year : '',
    'month' => $month > 0 ? (string)$month : '',
], $lq['query']);
if (!empty($lq['show_all'])) {
    $filters['page'] = 'all';
}

BulkActions::tryHandle('vacations', '/vacations', $filters);

$listOpts = [
    'q' => $q,
    'user_id' => $canSeeOthers ? $userId : 0,
    'sign' => $sign,
    'id_type' => $idType,
    'direction' => $direction,
    'year' => $year,
    'month' => $month,
    'types' => VacationsRepository::allowedTypes(),
    'show_user_only' => $showUserOnly,
    'scope_user_id' => $scopeUserId,
];

$result = VacationsRepository::list(array_merge($listOpts, [
    'limit' => ListQuery::sqlLimit($lq),
    'offset' => $lq['offset'],
    'order' => $lq['order_sql'],
]));

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'total' => $result['total'],
        'items' => $result['items'],
        'filters' => [
            'q' => $q,
            'user_id' => $userId > 0 ? $userId : null,
            'sign' => $sign > 0 ? $sign : null,
            'id_type' => $idType > 0 ? $idType : null,
            'direction' => $direction !== 0 ? $direction : null,
            'year' => $year > 0 ? $year : null,
            'month' => $month > 0 ? $month : null,
        ],
        'page' => $lq['page'],
        'per_page' => $lq['per_page'],
        'show_all' => $lq['show_all'],
        'can_see_others' => $canSeeOthers,
        'balance' => VacationsRepository::balanceFor($canSeeOthers ? $userId : Auth::userId(), $year),
    ]);
    return;
}

$facets = VacationsRepository::filterFacets($listOpts);
$staffFilter = $canSeeOthers ? UsersRepository::staffFilterOptions($facets['user_ids'], $userId) : [];

$bulkFlash = BulkActions::consumeFlash();

$periodTypes = VacationsRepository::allowedTypes();

$intersections = VacationsRepository::intersectionsFor($result['items']);

$schedule = $year > 0 ? VacationsRepository::scheduleForYear($listOpts) : [];

if ($year > 0 && $q === '' && $month === 0 && $sign === 0 && $idType === 0 && $direction === 0) {
    $haveInSchedule = [];
    foreach ($schedule as $sr) {
        $haveInSchedule[(int)$sr['user_id']] = true;
    }
    $teamIds = $canSeeOthers
        ? ($userId > 0 ? [$userId] : VacationsRepository::activeTeamUserIds())
        : [Auth::userId()];
    foreach ($teamIds as $tid) {
        if ($tid > 0 && !isset($haveInSchedule[$tid])) {
            $schedule[] = [
                'id' => 0,
                'user_id' => $tid,
                'dt_start' => 0,
                'dt_end' => 0,
                'days_long' => 0,
                'descr' => '',
                '_empty' => true,
            ];
        }
    }
}

$rowUserIds = [];
if ($userId > 0) {
    $rowUserIds[$userId] = true;
}
foreach ($result['items'] as $it) {
    $rowUserIds[(int)$it['user_id']] = true;
}
foreach ($intersections as $hits) {
    foreach ($hits as $h) {
        $rowUserIds[(int)$h['user_id']] = true;
    }
}
foreach ($schedule as $sr) {
    $rowUserIds[(int)$sr['user_id']] = true;
}
$staff = UsersRepository::staffNamesIncluding(array_keys($rowUserIds));

$scheduleSummary = [];
if ($schedule !== []) {
    $annualLimit = VacationsConfig::annualLimit();
    foreach ($schedule as $sr) {
        $suid = (int)$sr['user_id'];
        if (!array_key_exists($suid, $scheduleSummary)) {
            $scheduleSummary[$suid] = [
                'left' => VacationsRepository::leaveLeft($suid, $year, $annualLimit),
                'unpaid' => VacationsRepository::unpaidDaysForYear($suid, $year),
            ];
        }
    }
    usort($schedule, static function (array $a, array $b) use ($staff): int {
        $na = mb_strtolower((string)($staff[(int)$a['user_id']] ?? ('#' . (int)$a['user_id'])), 'UTF-8');
        $nb = mb_strtolower((string)($staff[(int)$b['user_id']] ?? ('#' . (int)$b['user_id'])), 'UTF-8');
        return strcmp($na, $nb)
            ?: ((int)$a['dt_start'] <=> (int)$b['dt_start'])
            ?: ((int)$a['id'] <=> (int)$b['id']);
    });
}

// Balance for the staff member in focus (self, or the filtered one for managers).
$balance = VacationsRepository::balanceFor($canSeeOthers ? $userId : Auth::userId(), $year);

$flash = '';
if (isset($_GET['booked'])) {
    $flash = t('vacations.flash.booked');
} elseif (isset($_GET['withdrawn'])) {
    $flash = t('vacations.flash.withdrawn');
} elseif (isset($_GET['signed'])) {
    $flash = t('vacations.flash.signed');
}
$flashWarn = isset($_GET['denied']) ? t('vacations.err.withdraw') : '';

View::render('list', [
    'title' => t('vacations.menu.list'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('vacations.menu.list'), 'current' => true],
    ]),
    'items' => $result['items'],
    'total' => $result['total'],
    'q' => $q,
    'userId' => $userId,
    'sign' => $sign,
    'idType' => $idType,
    'direction' => $direction,
    'year' => $year,
    'month' => $month,
    'years' => $facets['years'],
    'availableMonths' => $facets['months'],
    'periodTypes' => $periodTypes,
    'staff' => $staff,
    'staffFilter' => $staffFilter,
    'schedule' => $schedule,
    'scheduleSummary' => $scheduleSummary,
    'canSeeOthers' => $canSeeOthers,
    'canEdit' => $canSeeOthers && Auth::can('vacations.edit'),
    'intersections' => $intersections,
    'balance' => $balance,
    'flash' => $flash,
    'flashWarn' => $flashWarn,
    'sort' => $lq['sort'],
    'dir' => $lq['dir'],
    'page' => $lq['page'],
    'perPage' => $lq['per_page'],
    'showAll' => $lq['show_all'],
    'filters' => $filters,
    'bulkFlash' => $bulkFlash,
], 'layout', 'vacations');
