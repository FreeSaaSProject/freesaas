<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$message = '';
$error = '';
$report = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    $dryRun = !empty($_POST['dry_run']);
    if ($action === 'refs') {
        $report = InfodentRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = InfodentClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = InfodentScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = InfodentWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = InfodentPaymentsImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = InfodentOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('infodent.import.done');
        } else {
            $error = t('infodent.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
        }
    }
    if ($wantsJson) {
        if ($error !== '' && ($report === null || empty($report['ok']))) {
            AgentHttp::error($error !== '' ? $error : 'import failed', 400, ['report' => $report]);
            return;
        }
        AgentHttp::emit(['ok' => true, 'action' => $action, 'report' => $report]);
        return;
    }
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'api_ready' => InfodentConfig::apiReady(),
        'pull_enabled' => InfodentConfig::pullEnabled(),
        'push_enabled' => InfodentConfig::pushEnabled(),
        'appointment_sot' => InfodentConfig::appointmentSot(),
        'last_refs' => InfodentSyncStateRepository::get('import_refs'),
        'last_clients' => InfodentSyncStateRepository::get('import_clients'),
        'last_schedule' => InfodentSyncStateRepository::get('import_schedule'),
        'last_workweeks' => InfodentSyncStateRepository::get('import_workweeks'),
        'last_payments' => InfodentSyncStateRepository::get('import_payments'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('infodent.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('infodent.menu.status'), 'href' => '/infodent'],
        ['label' => t('infodent.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => InfodentConfig::apiReady(),
    'pull_enabled' => InfodentConfig::pullEnabled(),
    'push_enabled' => InfodentConfig::pushEnabled(),
    'appointment_sot' => InfodentConfig::appointmentSot(),
    'last_refs' => InfodentSyncStateRepository::get('import_refs'),
    'last_clients' => InfodentSyncStateRepository::get('import_clients'),
    'last_schedule' => InfodentSyncStateRepository::get('import_schedule'),
], 'layout', 'infodent');
