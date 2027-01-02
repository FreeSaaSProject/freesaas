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
        $report = MedeskRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = MedeskClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = MedeskScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = MedeskWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = MedeskPaymentsImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = MedeskOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('medesk.import.done');
        } else {
            $error = t('medesk.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => MedeskConfig::apiReady(),
        'pull_enabled' => MedeskConfig::pullEnabled(),
        'push_enabled' => MedeskConfig::pushEnabled(),
        'appointment_sot' => MedeskConfig::appointmentSot(),
        'data_scope' => MedeskConfig::configuredScope(),
        'effective_scope' => MedeskConfig::effectiveScope(),
        'last_refs' => MedeskSyncStateRepository::get('import_refs'),
        'last_clients' => MedeskSyncStateRepository::get('import_clients'),
        'last_schedule' => MedeskSyncStateRepository::get('import_schedule'),
        'last_workweeks' => MedeskSyncStateRepository::get('import_workweeks'),
        'last_payments' => MedeskSyncStateRepository::get('import_payments'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('medesk.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('medesk.menu.status'), 'href' => '/medesk'],
        ['label' => t('medesk.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => MedeskConfig::apiReady(),
    'pull_enabled' => MedeskConfig::pullEnabled(),
    'push_enabled' => MedeskConfig::pushEnabled(),
    'appointment_sot' => MedeskConfig::appointmentSot(),
    'data_scope' => MedeskConfig::configuredScope(),
    'effective_scope' => MedeskConfig::effectiveScope(),
    'last_refs' => MedeskSyncStateRepository::get('import_refs'),
    'last_clients' => MedeskSyncStateRepository::get('import_clients'),
    'last_schedule' => MedeskSyncStateRepository::get('import_schedule'),
], 'layout', 'medesk');
