<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$cameraId = (int)($_GET['camera_id'] ?? 0);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $alertId = (int)($_POST['alert_id'] ?? 0);
    if ($action === 'ack' && $alertId > 0 && Auth::can('video.view')) {
        $outcome = (string)($_POST['outcome'] ?? 'accepted');
        $res = VideoAlertsRepository::ack($alertId, Auth::userId(), $outcome, 'web');
        if ($wantsJson) {
            AgentHttp::emit($res);
            return;
        }
        if (!empty($res['ok'])) {
            flash_set('ok', t('video.ack.flash'));
        } else {
            flash_set('error', t('video.ack.err.' . (string)($res['error'] ?? 'not_found')));
        }
        redirect('/video/alerts' . ($cameraId > 0 ? ('?camera_id=' . $cameraId) : ''));
    }
}

$rows = VideoAlertsRepository::recent(100, $cameraId > 0 ? $cameraId : null);

if ($wantsJson) {
    AgentHttp::emit(['ok' => true, 'alerts' => $rows]);
    return;
}

$staffNames = [];
foreach (UsersRepository::listEnabledStaff() as $u) {
    $staffNames[(int)$u['id']] = $u['name'] !== '' ? $u['name'] : $u['login'];
}

View::render('alerts', [
    'title' => t('video.alerts.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('video.menu.alerts'), 'current' => true],
    ]),
    'rows' => $rows,
    'cameraId' => $cameraId,
    'staffNames' => $staffNames,
], 'layout', 'video');
