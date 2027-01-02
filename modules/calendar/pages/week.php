<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

// Menu / bare /calendar — restore last day|week mode (oper dayShowEnabled cookie).
if (!$wantsJson && request_path() === '/calendar') {
    $q = [];
    if (isset($_GET['staff']) && (string)$_GET['staff'] !== '') {
        $q[] = 'staff=' . rawurlencode((string)$_GET['staff']);
    }
    redirect(CalendarViewPref::homeUrl() . ($q !== [] ? ('?' . implode('&', $q)) : ''));
    return;
}

$dateParam = (string)(Router::param('date') ?? ($_GET['date'] ?? ''));
$dateParam = trim($dateParam);
if ($dateParam === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateParam)) {
    $dateParam = date('Y-m-d', DemoMode::now());
}
$anchor = strtotime($dateParam . ' 00:00:00');
if ($anchor === false) {
    $dateParam = date('Y-m-d', DemoMode::now());
    $anchor = strtotime($dateParam . ' 00:00:00') ?: DemoMode::now();
}

$monday = CalendarWeek::mondayOf($anchor);
$weekEnd = $monday + 7 * 86400;
$prevWeek = date('Y-m-d', $monday - 7 * 86400);
$nextWeek = date('Y-m-d', $monday + 7 * 86400);
$today = date('Y-m-d', DemoMode::now());
$days = CalendarWeek::days($monday);
$mondayDate = date('Y-m-d', $monday);

if (!$wantsJson) {
    CalendarViewPref::remember('week', $dateParam);
}

$staffId = (int)($_GET['staff'] ?? $_POST['staff'] ?? 0);
$myOnly = !empty(Auth::statusFlags()['EVT_MY_ONLY']);
if ($myOnly) {
    $staffId = Auth::userId();
}
$staffFilter = $staffId > 0 ? $staffId : null;

$canAssign = class_exists('WorkweeksRepository', false) && WorkweeksRepository::canAssign();
$shiftFlash = '';
$shiftError = '';

$weekRet = '/calendar/week/' . $mondayDate;
if ($staffId > 0 && !$myOnly) {
    $weekRet .= '?staff=' . $staffId;
}

if ($wantsJson && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    AgentHttp::error('Use workweeks agent ops for shift changes; week JSON is GET-only.', 400);
    return;
}

if ($canAssign && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['shift_action'])) {
    $postDate = trim((string)($_POST['shift_date'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $postDate)) {
        $postDate = $mondayDate;
    }
    $postDayStart = strtotime($postDate . ' 00:00:00');
    try {
        if ($postDayStart === false) {
            throw new RuntimeException(t('workweeks.err.invalid'));
        }
        $shiftFlash = WorkweeksRepository::handleDayPost($postDayStart, $_POST);
        $url = '/calendar/week/' . rawurlencode($postDate);
        $parts = [];
        if ($staffId > 0 && !$myOnly) {
            $parts[] = 'staff=' . $staffId;
        }
        $parts[] = 'shift_ok=1';
        $parts[] = 'shift_day=' . rawurlencode($postDate);
        redirect($url . '?' . implode('&', $parts));
        return;
    } catch (Throwable $e) {
        $shiftError = $e->getMessage();
    }
}
if (isset($_GET['shift_ok'])) {
    $shiftFlash = t('workweeks.msg.saved');
}

$reqBranch = isset($_GET['branch']) && $_GET['branch'] !== '' ? (int)$_GET['branch'] : null;
$events = CalendarTimeline::filterRowsByBranch(
    EventsRepository::listForDayRange($monday, $weekEnd, $staffFilter),
    $reqBranch
);
$procedures = CalendarTimeline::filterRowsByBranch(
    ProceduresRepository::listForDayRange($monday, $weekEnd, $staffFilter),
    $reqBranch
);
$orders = CalendarTimeline::filterRowsByBranch(
    CalendarTimeline::advanceOrdersForRange($monday, $weekEnd, $staffFilter),
    $reqBranch
);

// Freelance-admin scope (rates hide_calendar): hide specialists, collapse hidden types to «busy».
$scoped = CalendarViewScope::maskRows($events, $procedures, $orders);
$events = $scoped['events'];
$procedures = $scoped['procedures'];
$orders = $scoped['orders'];

$eventsByDate = CalendarWeek::groupByDate($events, 'dtstart');
$procsByDate = CalendarWeek::groupByDate($procedures, 'dtstart');
$ordersByDate = CalendarWeek::groupByDate($orders, 'dt_event');

$allOpIds = CalendarTimeline::collectOperatorIds($events, $procedures, $orders);
$shiftsByTs = WorkweeksRepository::listForDayRange($monday, $weekEnd);
$shiftsByDate = [];
foreach ($days as $day) {
    $shiftsByDate[$day['date']] = CalendarTimeline::filterRowsByBranch(
        $shiftsByTs[(int)$day['ts']] ?? [],
        $reqBranch
    );
    foreach ($shiftsByDate[$day['date']] as $sh) {
        $allOpIds[] = (int)$sh['id_operator'];
    }
}
$colors = CalendarTimeline::operatorColors($allOpIds);

$canEdit = Auth::can('calendar.edit');
$canCreate = EventsRepository::canCreate();
$gridHeight = CalendarTimeline::gridHeight();
$hours = CalendarTimeline::hours();

$assignableFull = $canAssign ? WorkweeksRepository::listAssignableStaff() : [];
$assignLabels = [];
foreach ($assignableFull as $sid => $info) {
    $assignLabels[(int)$sid] = (string)($info['label'] ?? '');
}
$assignLabels = UsersRepository::decorateStaffLabels($assignLabels);
$assignableStaff = [];
foreach ($assignableFull as $sid => $info) {
    $assignableStaff[$sid] = $assignLabels[(int)$sid] ?? (string)($info['label'] ?? '');
}

$tableMaps = (class_exists('TablesRepository', false) && TablesRepository::isActive())
    ? TablesRepository::labelMaps(false)
    : ['plain' => [], 'html' => []];

$dayColumns = [];
foreach ($days as $day) {
    $d = $day['date'];
    $dayEvents = $eventsByDate[$d] ?? [];
    $dayProcs = $procsByDate[$d] ?? [];
    $dayOrders = $ordersByDate[$d] ?? [];
    $shifts = CalendarViewScope::filterShifts($shiftsByDate[$d] ?? [], (int)$day['ts']);
    // EVT_MY_ONLY: still show all shift neighbours (admin/masseurs on duty);
    // events/procedures stay filtered via $staffFilter. Director ?staff= narrows badges.
    if ($staffId > 0 && !$myOnly) {
        $shifts = array_values(array_filter(
            $shifts,
            static fn(array $sh): bool => (int)$sh['id_operator'] === $staffId
        ));
    }

    $opIds = CalendarTimeline::stackOperatorIds($shifts, $dayEvents, $dayProcs, $dayOrders);
    if ($staffId > 0 && $opIds === []) {
        $opIds = [$staffId];
    }
    $stacks = CalendarTimeline::staffStacks($opIds);
    $chips = CalendarTimeline::chipsForDay(
        $day['ts'],
        $dayEvents,
        $dayProcs,
        $stacks,
        $colors,
        $canEdit,
        $dayOrders,
        $shifts
    );
    foreach ($chips as &$chip) {
        if (($chip['kind'] === 'event' || $chip['kind'] === 'block') && $canEdit) {
            $chip['href'] .= '?ret=' . rawurlencode($weekRet);
        }
        if ($chip['kind'] === 'order') {
            $chip['href'] .= (strpos($chip['href'], '?') !== false ? '&' : '?') . 'ret=' . rawurlencode($weekRet);
        }
    }
    unset($chip);

    $shiftLabels = [];
    $shiftDefaultPcs = class_exists('WorkweeksRepository', false)
        ? WorkweeksRepository::defaultPriceColsForOperators(array_map(
            static fn(array $sh): int => (int)($sh['id_operator'] ?? 0),
            $shifts
        ))
        : [];
    foreach ($shifts as $sh) {
        $oid = (int)$sh['id_operator'];
        $name = (string)($sh['operator_name'] !== '' ? $sh['operator_name'] : ('#' . $oid));
        $c = $colors[$oid] ?? null;
        if ($c === null) {
            $bg = trim((string)($sh['color'] ?? ''));
            $fg = trim((string)($sh['color_text'] ?? ''));
            $c = [
                'bg' => $bg !== '' ? $bg : 'var(--bg-input)',
                'fg' => $fg !== '' ? $fg : 'var(--text)',
            ];
        }
        $group = (int)($sh['group'] ?? 0);
        $label = CalendarTimeline::acronym($name);
        if (class_exists('WorkweeksRepository', false)) {
            $label .= WorkweeksRepository::shiftChipSuffix(
                (int)($sh['price_col'] ?? 1),
                (int)($shiftDefaultPcs[$oid] ?? 0)
            );
        } elseif ((int)($sh['price_col'] ?? 1) > 1) {
            $label .= (int)$sh['price_col'];
        }
        // Tables/nazcab are today-only — never show table markers on other days.
        $idTable = ($d === $today) ? (int)($sh['id_table'] ?? 0) : 0;
        $tablePlain = ($idTable > 0 && isset($tableMaps['plain'][$idTable]))
            ? (string)$tableMaps['plain'][$idTable]
            : '';
        $tableHtml = ($idTable > 0 && isset($tableMaps['html'][$idTable]))
            ? (string)$tableMaps['html'][$idTable]
            : '';
        $full = $name;
        if ($tablePlain !== '') {
            $full .= ' · ' . $tablePlain;
        }
        $shiftLabels[] = [
            'id' => $oid,
            'label' => $label,
            'full' => $full,
            'bg' => $c['bg'],
            'fg' => $c['fg'],
            'group' => $group,
            'price_col' => (int)($sh['price_col'] ?? 1),
            'id_table' => $idTable,
            'table_label' => $tablePlain,
            'table_html' => $tableHtml,
        ];
    }
    if (class_exists('ProceduresDayLoad', false)) {
        $ts = (int)($day['ts'] ?? 0);
        $shiftLabels = ProceduresDayLoad::decorateShiftLabels(
            $shiftLabels,
            ProceduresDayLoad::forDay($ts, $ts + 86400, $staffFilter)
        );
    }

    $dayColumns[] = [
        'day' => $day,
        'shifts' => $shiftLabels,
        'chips' => $chips,
        'hour_marks' => [],
        'passed' => CalendarTimeline::passedOverlay($day['ts']),
        'manage' => $canAssign,
    ];
}

$weekBdayDates = [];
foreach ($dayColumns as $col) {
    $d = (string)($col['day']['date'] ?? '');
    if ($d !== '') {
        $weekBdayDates[] = $d;
    }
}
$weekBirthdays = class_exists('UsersRepository', false)
    ? UsersRepository::birthdaysForDates($weekBdayDates)
    : [];
foreach ($dayColumns as $i => $col) {
    $d = (string)($col['day']['date'] ?? '');
    $dayColumns[$i]['birthdays'] = $weekBirthdays[$d] ?? [];
}

$staffOptions = [];
if (!$myOnly) {
    foreach (UsersRepository::listEnabledStaff() as $u) {
        $label = UsersRepository::staffOptionLabel($u);
        $staffOptions[(int)$u['id']] = $label;
    }
    $staffOptions = CalendarViewScope::filterStaffChoices($staffOptions, $monday, $staffId);
}

$rangeLabel = CalendarWeek::rangeLabel($monday);
$weekOptions = CalendarWeek::weekOptions($monday, 40, 40);
$openShiftDay = trim((string)($_GET['shift_day'] ?? ''));
if ($openShiftDay !== 'all' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $openShiftDay)) {
    $openShiftDay = '';
}

$dayStatsHtml = CalendarDayStats::collect($days, $staffFilter, 'week');

if ($wantsJson) {
    $daysOut = [];
    foreach ($days as $day) {
        $d = $day['date'];
        $dayShifts = CalendarViewScope::filterShifts($shiftsByDate[$d] ?? [], (int)$day['ts']);
        if ($staffId > 0 && !$myOnly) {
            $dayShifts = array_values(array_filter(
                $dayShifts,
                static fn(array $sh): bool => (int)$sh['id_operator'] === $staffId
            ));
        }
        $daysOut[] = [
            'date' => $d,
            'weekday' => $day['weekday'] ?? '',
            'is_today' => !empty($day['is_today']),
            'events' => EventsRepository::listForAgent($eventsByDate[$d] ?? []),
            'procedures' => CalendarTimeline::proceduresForAgent($procsByDate[$d] ?? []),
            'orders' => CalendarTimeline::ordersForAgent($ordersByDate[$d] ?? []),
            'shifts' => WorkweeksRepository::listForAgent($dayShifts),
        ];
    }
    AgentHttp::emit([
        'ok' => true,
        'monday' => $mondayDate,
        'anchor_date' => $dateParam,
        'range_label' => $rangeLabel,
        'staff_id' => $staffFilter,
        'staff_locked' => $myOnly,
        'can_edit' => $canEdit,
        'can_create' => $canCreate,
        'can_delete' => Auth::can('calendar.delete') && Auth::capability('EVT_DELETE'),
        'days' => $daysOut,
        'hint' => 'Match blocks via days[].events[].is_block=1; delete with calendar.events.delete id=events[].id',
    ]);
    return;
}

$dayColumns = CalendarTimelineEnrich::enrichColumns($dayColumns, $hours, 'week');

View::render('week', [
    'title' => t('calendar.week.title', ['range' => $rangeLabel]),
    'breadcrumbs' => Breadcrumbs::withHome([
        [
            'label' => t('calendar.menu.week'),
            'href' => '/calendar/week/' . date('Y-m-d', CalendarWeek::mondayOf(strtotime($today . ' 00:00:00') ?: DemoMode::now())),
            'current' => true,
        ],
    ]),
    'breadcrumbs_aria' => t('calendar.week.aria'),
    'date' => $dateParam,
    'monday' => $mondayDate,
    'rangeLabel' => $rangeLabel,
    'prevWeek' => $prevWeek,
    'nextWeek' => $nextWeek,
    'today' => $today,
    'dayColumns' => $dayColumns,
    'hours' => $hours,
    'gridHeight' => $gridHeight,
    'pxPerHour' => CalendarTimeline::PX_PER_HOUR,
    'staffId' => $staffId,
    'staffOptions' => $staffOptions,
    'staffLocked' => $myOnly,
    'canCreate' => $canCreate,
    'canAssign' => $canAssign,
    'canTables' => class_exists('WorkweeksRepository', false) && WorkweeksRepository::canNazcab() && (
        WorkweeksRepository::tablesActive()
        || WorkweeksRepository::nazcabBadgesAvailable()
    ),
    'weekOptions' => $weekOptions,
    'shiftFlash' => $shiftFlash,
    'shiftError' => $shiftError,
    'openShiftDay' => $openShiftDay,
    'weekRet' => $weekRet,
    'dayStatsHtml' => $dayStatsHtml,
    'main_flush' => true,
], 'layout', 'calendar');
