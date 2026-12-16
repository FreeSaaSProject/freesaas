<?php
declare(strict_types=1);

/**
 * Staff meetings (KIND=meeting): list for the current user + simple create form.
 * GET  /calendar/meetings?date_from=&date_to=
 * POST action=create|respond|cancel
 */
$wantsJson = AgentHttp::wantsJson();

if (!CalendarMeetings::enabled()) {
    if ($wantsJson) {
        AgentHttp::error(t('calendar.meetings.err.disabled'), 404);
        return;
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('calendar.meetings.err.disabled'),
    ], 'error', 'core');
    return;
}

$userId = Auth::userId();
$canEdit = Auth::can('calendar.edit');
$message = '';
$error = '';
$out = [];

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $action = (string)($_POST['action'] ?? 'create');
        if ($action === 'create') {
            if (!$canEdit) {
                throw new InvalidArgumentException(t('calendar.meetings.err.forbidden'));
            }
            $ids = $_POST['attendees'] ?? [];
            if (is_string($ids)) {
                $ids = array_filter(array_map('trim', explode(',', $ids)), static fn(string $s): bool => $s !== '');
            }
            $out['event_id'] = CalendarMeetings::create($userId, [
                'title' => (string)($_POST['title'] ?? ''),
                'descr' => (string)($_POST['descr'] ?? ''),
                'dtstart' => EventsRepository::localToTs((string)($_POST['dtstart'] ?? '')),
                'dtend' => EventsRepository::localToTs((string)($_POST['dtend'] ?? '')),
                'attendees' => is_array($ids) ? $ids : [],
            ]);
            $message = t('calendar.meetings.flash.created');
        } elseif ($action === 'respond') {
            $status = (string)($_POST['status'] ?? '');
            CalendarMeetings::respond((int)($_POST['event_id'] ?? 0), $userId, $status);
            $message = t('calendar.meetings.flash.responded');
        } elseif ($action === 'cancel') {
            if (!$canEdit) {
                throw new InvalidArgumentException(t('calendar.meetings.err.forbidden'));
            }
            CalendarMeetings::cancel((int)($_POST['event_id'] ?? 0), $userId);
            $message = t('calendar.meetings.flash.cancelled');
        } else {
            throw new InvalidArgumentException(t('calendar.meetings.err.action'));
        }
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'message' => $message] + $out);
            return;
        }
        if ($action === 'create' || $action === 'cancel') {
            redirect('/calendar/meetings');
            return;
        }
    } catch (Throwable $e) {
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
    }
}

$dateFrom = trim((string)($_GET['date_from'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $dateFrom = date('Y-m-d', DemoMode::now());
}
$dateTo = trim((string)($_GET['date_to'] ?? ''));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $dateTo = date('Y-m-d', (int)strtotime($dateFrom . ' 00:00:00') + 30 * 86400);
}
$fromTs = (int)strtotime($dateFrom . ' 00:00:00');
$toTs = (int)strtotime($dateTo . ' 00:00:00') + 86400;
if ($toTs <= $fromTs) {
    $toTs = $fromTs + 86400;
}
if ($toTs - $fromTs > 186 * 86400) {
    $toTs = $fromTs + 186 * 86400;
    $dateTo = date('Y-m-d', $toTs - 86400);
}

$meetings = CalendarMeetings::listForUser($userId, $fromTs, $toTs);
$staff = UsersRepository::staffNamesIncluding([]);

if ($wantsJson) {
    $items = [];
    foreach ($meetings as $m) {
        $items[] = [
            'id' => $m['id'],
            'title' => (string)$m['title'],
            'descr' => (string)$m['descr'],
            'dtstart' => $m['dtstart'],
            'dtend' => $m['dtend'],
            'dtstart_iso' => date('c', $m['dtstart']),
            'dtend_iso' => date('c', $m['dtend']),
            'organizer_id' => $m['organizer_id'],
            'my_status' => $m['my_status'],
            'attendees' => $m['attendees'],
        ];
    }
    AgentHttp::emit([
        'ok' => true,
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'total' => count($items),
        'items' => $items,
    ]);
    return;
}

$defStart = (int)(ceil(DemoMode::now() / 900) * 900);
View::render('meetings', [
    'title' => t('calendar.meetings.title'),
    'message' => $message,
    'error' => $error,
    'meetings' => $meetings,
    'staff' => $staff,
    'userId' => $userId,
    'canEdit' => $canEdit,
    'dateFrom' => $dateFrom,
    'dateTo' => $dateTo,
    'defStart' => date('Y-m-d\TH:i', $defStart),
    'defEnd' => date('Y-m-d\TH:i', $defStart + 3600),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('calendar.menu.week'), 'href' => '/calendar'],
        ['label' => t('calendar.menu.meetings'), 'current' => true],
    ]),
], 'layout', 'calendar');
