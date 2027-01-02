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
        $report = ArchimedRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = ArchimedClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = ArchimedScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = ArchimedWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = ArchimedPaymentsImporter::run($dryRun);
    } elseif ($action === 'clinical') {
        $report = ArchimedClinicalImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = ArchimedOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('archimed.import.done');
        } else {
            $error = t('archimed.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => ArchimedConfig::apiReady(),
        'pull_enabled' => ArchimedConfig::pullEnabled(),
        'push_enabled' => ArchimedConfig::pushEnabled(),
        'appointment_sot' => ArchimedConfig::appointmentSot(),
        'data_scope' => ArchimedConfig::configuredScope(),
        'effective_scope' => ArchimedConfig::effectiveScope(),
        'last_refs' => ArchimedSyncStateRepository::get('import_refs'),
        'last_clients' => ArchimedSyncStateRepository::get('import_clients'),
        'last_schedule' => ArchimedSyncStateRepository::get('import_schedule'),
        'last_workweeks' => ArchimedSyncStateRepository::get('import_workweeks'),
        'last_payments' => ArchimedSyncStateRepository::get('import_payments'),
        'last_clinical' => ArchimedSyncStateRepository::get('import_clinical'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('archimed.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('archimed.menu.status'), 'href' => '/archimed'],
        ['label' => t('archimed.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => ArchimedConfig::apiReady(),
    'pull_enabled' => ArchimedConfig::pullEnabled(),
    'push_enabled' => ArchimedConfig::pushEnabled(),
    'appointment_sot' => ArchimedConfig::appointmentSot(),
    'data_scope' => ArchimedConfig::configuredScope(),
    'effective_scope' => ArchimedConfig::effectiveScope(),
    'last_refs' => ArchimedSyncStateRepository::get('import_refs'),
    'last_clients' => ArchimedSyncStateRepository::get('import_clients'),
    'last_schedule' => ArchimedSyncStateRepository::get('import_schedule'),
], 'layout', 'archimed');
