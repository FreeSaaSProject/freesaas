<?php
declare(strict_types=1);

$viewerId = Auth::userId();
$issuedToken = '';
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = $_POST;
    if (AgentHttp::wantsJson() && empty($in)) {
        $raw = file_get_contents('php://input');
        $dec = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($dec)) {
            $in = $dec;
        }
    }
    $action = strtolower(trim((string)($in['action'] ?? 'save_settings')));
    try {
        if ($action === 'save_settings') {
            TimetrackConfig::saveGlobal(
                (int)($in['idle_gap_min'] ?? TimetrackConfig::idleGapMinutes()),
                (int)($in['raw_retention_days'] ?? TimetrackConfig::rawRetentionDays())
            );
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'idle_gap_min' => TimetrackConfig::idleGapMinutes(), 'raw_retention_days' => TimetrackConfig::rawRetentionDays()]);
                return;
            }
            flash_set('ok', t('timetrack.flash.saved'));
            redirect('/timetrack/settings');
            return;
        }
        if ($action === 'save_project_rules') {
            $pid = max(0, (int)($in['project_id'] ?? 0));
            $rawRules = (string)($in['folder_rules'] ?? '');
            $lines = preg_split('/\r?\n/', $rawRules) ?: [];
            TimetrackConfig::saveProjectFolderRules($pid, $lines);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'project_id' => $pid, 'rules' => TimetrackConfig::getProjectFolderRules($pid)]);
                return;
            }
            flash_set('ok', t('timetrack.flash.saved'));
            redirect('/timetrack/settings');
            return;
        }
        if ($action === 'create_device') {
            $uid = max(1, (int)($in['user_id'] ?? $viewerId));
            $created = TimetrackDeviceAuth::createDevice(
                $uid,
                (string)($in['device_id'] ?? ''),
                (string)($in['label'] ?? ''),
                (string)($in['source'] ?? 'cursor'),
                $viewerId
            );
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'device' => $created], 201);
                return;
            }
            $issuedToken = $created['token'];
        }
        if ($action === 'revoke_device') {
            $did = max(0, (int)($in['device_row_id'] ?? 0));
            TimetrackDeviceAuth::revokeDevice($did);
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'revoked_id' => $did]);
                return;
            }
            flash_set('ok', t('timetrack.flash.device_revoked'));
            redirect('/timetrack/settings');
            return;
        }
        if ($action === 'recalc') {
            $cnt = TimetrackCalculator::recalcAll();
            if (AgentHttp::wantsJson()) {
                AgentHttp::emit(['ok' => true, 'recalculated_entries' => $cnt]);
                return;
            }
            flash_set('ok', t('timetrack.flash.recalc_done'));
            redirect('/timetrack/settings');
            return;
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($error, 400, ['code' => 'validation_error']);
            return;
        }
    }
}

$devices = TimetrackDeviceAuth::listDevices();
$projectsRes = ProjectsRepository::listProjects(['status' => 'active', 'limit' => 200], $viewerId, true);
$folderRules = TimetrackConfig::listAllFolderRules();

if (AgentHttp::wantsJson()) {
    $safeDevices = [];
    foreach ($devices as $d) {
        unset($d['TOKEN_HASH']);
        $safeDevices[] = $d;
    }
    AgentHttp::emit([
        'ok' => true,
        'idle_gap_min' => TimetrackConfig::idleGapMinutes(),
        'raw_retention_days' => TimetrackConfig::rawRetentionDays(),
        'timezone' => TimetrackConfig::timezone(),
        'devices' => $safeDevices,
        'folder_rules' => $folderRules,
    ]);
    return;
}

$staff = UsersRepository::listEnabledStaff();
$staffNames = UsersRepository::staffNamesIncluding(array_map(static fn (array $d): int => (int)$d['USER_ID'], $devices));

View::render('settings', [
    'title' => t('timetrack.title.settings'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('timetrack.menu.settings'), 'current' => true],
    ]),
    'idleGapMin' => TimetrackConfig::idleGapMinutes(),
    'rawRetentionDays' => TimetrackConfig::rawRetentionDays(),
    'devices' => $devices,
    'projects' => $projectsRes['rows'],
    'folderRules' => $folderRules,
    'staff' => $staff,
    'staffNames' => $staffNames,
    'issuedToken' => $issuedToken,
    'error' => $error,
], 'layout', 'timetrack');
