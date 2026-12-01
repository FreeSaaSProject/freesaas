<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$canSeeOthers = VacationsRepository::canSeeOthers();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$src = $isPost ? $_POST : $_GET;

$thisYear = (int)date('Y');
$year = (int)($src['year'] ?? $thisYear);
if ($year < $thisYear || $year > $thisYear + 1) {
    $year = $thisYear;
}
$len = (int)($src['len'] ?? 0);
$len = $len > 0 ? $len : null;
$unpaidOn = VacationsConfig::unpaidEnabled();
$wantType = (int)($src['type'] ?? 1);
$type = ($wantType === 2 && $unpaidOn) ? 2 : 1;
$userId = Auth::userId();
if ($canSeeOthers && (int)($src['user_id'] ?? 0) > 0) {
    $userId = (int)$src['user_id'];
}

$staff = [];
foreach (UsersRepository::listEnabledStaff() as $u) {
    $staff[(int)$u['id']] = trim((string)$u['name']) !== '' ? (string)$u['name'] : (string)$u['login'];
}
if (!isset($staff[$userId])) {
    if ($wantsJson) {
        AgentHttp::error(t('vacations.err.user_required'), 400);
        return;
    }
    $userId = Auth::userId();
}

$error = '';
if ($isPost) {
    try {
        $listYear = $year;
        if ($wantType === 2) {
            $startRaw = (string)($src['start'] ?? '');
            $id = VacationsWizard::bookUnpaid($userId, $startRaw, (int)($src['days'] ?? 0));
            $listYear = (int)substr($startRaw, 0, 4);
        } else {
            $id = VacationsWizard::book($userId, $year, (string)($src['slot'] ?? ''), $len);
        }
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'saved' => true]);
            return;
        }
        redirect('/vacations?' . http_build_query([
            'booked' => $id,
            'year' => $listYear,
            'user_id' => $canSeeOthers ? $userId : null,
        ]));
        return;
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
    }
}

$state = VacationsWizard::state($userId, $year, $len);

if ($wantsJson) {
    $windows = [];
    foreach ($state['windows'] as $w) {
        $windows[] = [
            'start' => date('Y-m-d', $w['start']),
            'end' => date('Y-m-d', $w['end']),
            'slot' => VacationsWizard::slotValue($w['start'], $w['end']),
        ];
    }
    $closed = [];
    foreach ($state['closed'] as $c) {
        $closed[] = [
            'start' => date('Y-m-d', $c['start']),
            'end' => date('Y-m-d', $c['end']),
            'days' => $c['days'],
            'kind' => $c['kind'],
            'user_id' => $c['user_id'] > 0 ? $c['user_id'] : null,
            'label' => $c['label'],
        ];
    }
    AgentHttp::emit([
        'ok' => true,
        'user_id' => $userId,
        'year' => $year,
        'limit' => $state['limit'],
        'left' => $state['left'],
        'len' => $state['len'],
        'lengths' => $state['lengths'],
        'windows' => $windows,
        'closed' => $closed,
        'unpaid' => [
            'enabled' => $unpaidOn,
            'max_days' => VacationsConfig::unpaidMaxDays(),
        ],
    ]);
    return;
}

$unpaidStart = trim((string)($src['start'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $unpaidStart)) {
    $unpaidStart = date('Y-m-d', (int)strtotime('+1 day'));
}
$unpaidDays = (int)($src['days'] ?? 0);
if ($unpaidDays < 1) {
    $unpaidDays = 7;
}

View::render('book', [
    'title' => t('vacations.wizard.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('vacations.menu.list'), 'href' => '/vacations'],
        ['label' => t('vacations.wizard.title'), 'current' => true],
    ]),
    'state' => $state,
    'staff' => $staff,
    'canSeeOthers' => $canSeeOthers,
    'years' => [$thisYear, $thisYear + 1],
    'type' => $type,
    'unpaidOn' => $unpaidOn,
    'unpaidMax' => VacationsConfig::unpaidMaxDays(),
    'unpaidStart' => $unpaidStart,
    'unpaidDays' => min($unpaidDays, VacationsConfig::unpaidMaxDays()),
    'error' => $error,
], 'layout', 'vacations');
