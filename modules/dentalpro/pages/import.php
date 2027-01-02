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
        $report = DentalproRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = DentalproClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = DentalproScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = DentalproWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = DentalproPaymentsImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = DentalproOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('dentalpro.import.done');
        } else {
            $error = t('dentalpro.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => DentalproConfig::apiReady(),
        'pull_enabled' => DentalproConfig::pullEnabled(),
        'push_enabled' => DentalproConfig::pushEnabled(),
        'appointment_sot' => DentalproConfig::appointmentSot(),
        'data_scope' => DentalproConfig::configuredScope(),
        'effective_scope' => DentalproConfig::effectiveScope(),
        'last_refs' => DentalproSyncStateRepository::get('import_refs'),
        'last_clients' => DentalproSyncStateRepository::get('import_clients'),
        'last_schedule' => DentalproSyncStateRepository::get('import_schedule'),
        'last_workweeks' => DentalproSyncStateRepository::get('import_workweeks'),
        'last_payments' => DentalproSyncStateRepository::get('import_payments'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('dentalpro.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('dentalpro.menu.status'), 'href' => '/dentalpro'],
        ['label' => t('dentalpro.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => DentalproConfig::apiReady(),
    'pull_enabled' => DentalproConfig::pullEnabled(),
    'push_enabled' => DentalproConfig::pushEnabled(),
    'appointment_sot' => DentalproConfig::appointmentSot(),
    'data_scope' => DentalproConfig::configuredScope(),
    'effective_scope' => DentalproConfig::effectiveScope(),
    'last_refs' => DentalproSyncStateRepository::get('import_refs'),
    'last_clients' => DentalproSyncStateRepository::get('import_clients'),
    'last_schedule' => DentalproSyncStateRepository::get('import_schedule'),
], 'layout', 'dentalpro');
