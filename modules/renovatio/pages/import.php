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
        $report = RenovatioRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = RenovatioClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = RenovatioScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = RenovatioWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = RenovatioPaymentsImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = RenovatioOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('renovatio.import.done');
        } else {
            $error = t('renovatio.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => RenovatioConfig::apiReady(),
        'pull_enabled' => RenovatioConfig::pullEnabled(),
        'push_enabled' => RenovatioConfig::pushEnabled(),
        'appointment_sot' => RenovatioConfig::appointmentSot(),
        'data_scope' => RenovatioConfig::configuredScope(),
        'effective_scope' => RenovatioConfig::effectiveScope(),
        'last_refs' => RenovatioSyncStateRepository::get('import_refs'),
        'last_clients' => RenovatioSyncStateRepository::get('import_clients'),
        'last_schedule' => RenovatioSyncStateRepository::get('import_schedule'),
        'last_workweeks' => RenovatioSyncStateRepository::get('import_workweeks'),
        'last_payments' => RenovatioSyncStateRepository::get('import_payments'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('renovatio.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('renovatio.menu.status'), 'href' => '/renovatio'],
        ['label' => t('renovatio.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => RenovatioConfig::apiReady(),
    'pull_enabled' => RenovatioConfig::pullEnabled(),
    'push_enabled' => RenovatioConfig::pushEnabled(),
    'appointment_sot' => RenovatioConfig::appointmentSot(),
    'data_scope' => RenovatioConfig::configuredScope(),
    'effective_scope' => RenovatioConfig::effectiveScope(),
    'last_refs' => RenovatioSyncStateRepository::get('import_refs'),
    'last_clients' => RenovatioSyncStateRepository::get('import_clients'),
    'last_schedule' => RenovatioSyncStateRepository::get('import_schedule'),
], 'layout', 'renovatio');
