<?php
declare(strict_types=1);

$message = '';
$error = '';
$action = trim((string)($_POST['action'] ?? 'save'));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if ($action === 'run_worker') {
            $limit = min(100, max(1, (int)($_POST['limit'] ?? 20)));
            $res = GcalSyncService::drain($limit, true);
            $message = t('gcal.settings.worker_ok', ['n' => (string)$res['processed']]);
        } elseif ($action === 'probe') {
            $uid = Auth::userId();
            if (!GcalConfig::staffCalendarReady($uid) && !GcalSyncRepository::getToken($uid)) {
                throw new RuntimeException(t('gcal.settings.probe_fail'));
            }
            $cals = GcalApi::listCalendars($uid);
            $message = t('gcal.settings.probe_ok', ['n' => (string)count($cals)]);
        } elseif ($action === 'save_cals') {
            $userId = (int)($_POST['user_id'] ?? 0);
            if ($userId <= 0 || !GcalSyncRepository::getToken($userId)) {
                throw new RuntimeException(t('gcal.oauth.fail'));
            }
            $active = trim((string)($_POST['active_calendar_id'] ?? ''));
            $done = trim((string)($_POST['done_calendar_id'] ?? ''));
            if ($done === '') {
                $done = $active;
            }
            GcalSyncRepository::setCalendars($userId, $active, $done);
            $message = t('gcal.settings.saved');
        } elseif ($action === 'use_primary') {
            $userId = (int)($_POST['user_id'] ?? 0);
            $tok = GcalSyncRepository::getToken($userId);
            if ($userId <= 0 || !$tok) {
                throw new RuntimeException(t('gcal.oauth.fail'));
            }
            $primary = '';
            foreach (GcalApi::listCalendars($userId) as $c) {
                if (!empty($c['primary'])) {
                    $primary = (string)$c['id'];
                    break;
                }
                if ($primary === '') {
                    $primary = (string)$c['id'];
                }
            }
            if ($primary === '') {
                throw new RuntimeException(t('gcal.settings.probe_fail'));
            }
            GcalSyncRepository::setCalendars($userId, $primary, $primary);
            $message = t('gcal.settings.saved');
        } else {
            Config::set('gcal', 'enabled', !empty($_POST['enabled']) ? '1' : '0');
            Config::set('gcal', 'client_id', trim((string)($_POST['client_id'] ?? '')));
            $secret = trim((string)($_POST['client_secret'] ?? ''));
            if ($secret !== '') {
                Config::set('gcal', 'client_secret', $secret);
            }
            Config::set('gcal', 'redirect_uri', trim((string)($_POST['redirect_uri'] ?? '')));
            Config::set('gcal', 'workday_start', trim((string)($_POST['workday_start'] ?? '09:00')));
            Config::set('gcal', 'workday_end', trim((string)($_POST['workday_end'] ?? '18:00')));
            Config::set('gcal', 'task_times_enabled', !empty($_POST['task_times_enabled']) ? '1' : '0');
            Config::set('gcal', 'sync_tasks', !empty($_POST['sync_tasks']) ? '1' : '0');
            Config::set('gcal', 'sync_events', !empty($_POST['sync_events']) ? '1' : '0');
            Config::set('gcal', 'sync_orders', !empty($_POST['sync_orders']) ? '1' : '0');
            Config::set('gcal', 'export_availability', !empty($_POST['export_availability']) ? '1' : '0');
            Config::set(
                'gcal',
                'availability_horizon_days',
                (string)max(1, min(90, (int)($_POST['availability_horizon_days'] ?? 14)))
            );
            GcalConfig::ensureInstanceId();
            $message = t('gcal.settings.saved');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$staff = GcalSyncRepository::staffOverview();
$calendarsByUser = [];
foreach ($staff as $s) {
    if (!empty($s['connected'])) {
        $calendarsByUser[(int)$s['ID']] = GcalApi::listCalendars((int)$s['ID']);
    }
}
$pending = GcalSyncRepository::pendingCount();
$defaultRedirect = GcalConfig::redirectUri();

if (AgentHttp::wantsJson()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit([
        'ok' => true,
        'message' => $message,
        'enabled' => GcalConfig::enabled(),
        'client_id' => GcalConfig::clientId(),
        'client_secret_set' => GcalConfig::clientSecret() !== '',
        'redirect_uri' => GcalConfig::redirectUri(),
        'workday_start' => GcalConfig::workdayStart(),
        'workday_end' => GcalConfig::workdayEnd(),
        'task_times_enabled' => GcalConfig::taskTimesEnabled(),
        'sync_tasks' => GcalConfig::syncTasks(),
        'sync_events' => GcalConfig::syncEvents(),
        'sync_orders' => GcalConfig::syncOrders(),
        'export_availability' => GcalConfig::exportAvailability(),
        'availability_horizon_days' => GcalConfig::availabilityHorizonDays(),
        'instance_id' => GcalConfig::instanceId(),
        'queue_pending' => $pending,
        'staff' => $staff,
        'ask_user' => t('gcal.setup.ask.connect'),
    ]);
}

View::render('settings', [
    'title' => t('gcal.settings.title'),
    'message' => $message,
    'error' => $error,
    'enabled' => GcalConfig::enabled(),
    'clientId' => GcalConfig::clientId(),
    'clientSecretSet' => GcalConfig::clientSecret() !== '',
    'redirectUri' => (string)Config::get('gcal', 'redirect_uri', ''),
    'defaultRedirect' => $defaultRedirect,
    'workdayStart' => GcalConfig::workdayStart(),
    'workdayEnd' => GcalConfig::workdayEnd(),
    'taskTimesEnabled' => GcalConfig::taskTimesEnabled(),
    'syncTasks' => GcalConfig::syncTasks(),
    'syncEvents' => GcalConfig::syncEvents(),
    'syncOrders' => GcalConfig::syncOrders(),
    'exportAvailability' => GcalConfig::exportAvailability(),
    'availabilityHorizonDays' => GcalConfig::availabilityHorizonDays(),
    'workweeksEnabled' => ModuleManager::isEnabled('workweeks'),
    'staff' => $staff,
    'calendarsByUser' => $calendarsByUser,
    'pending' => $pending,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('core.menu.group.system'), 'href' => '/settings'],
        ['label' => t('gcal.menu.settings'), 'current' => true],
    ]),
], 'layout', 'gcal');
