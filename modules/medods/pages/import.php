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
        $report = MedodsRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = MedodsClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = MedodsScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = MedodsWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = MedodsPaymentsImporter::run($dryRun);
    } elseif ($action === 'clinical') {
        $report = MedodsClinicalImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = MedodsOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('medods.import.done');
        } else {
            $error = t('medods.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => MedodsConfig::apiReady(),
        'pull_enabled' => MedodsConfig::pullEnabled(),
        'push_enabled' => MedodsConfig::pushEnabled(),
        'appointment_sot' => MedodsConfig::appointmentSot(),
        'data_scope' => MedodsConfig::configuredScope(),
        'effective_scope' => MedodsConfig::effectiveScope(),
        'last_refs' => MedodsSyncStateRepository::get('import_refs'),
        'last_clients' => MedodsSyncStateRepository::get('import_clients'),
        'last_schedule' => MedodsSyncStateRepository::get('import_schedule'),
        'last_workweeks' => MedodsSyncStateRepository::get('import_workweeks'),
        'last_payments' => MedodsSyncStateRepository::get('import_payments'),
        'last_clinical' => MedodsSyncStateRepository::get('import_clinical'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('medods.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('medods.menu.status'), 'href' => '/medods'],
        ['label' => t('medods.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => MedodsConfig::apiReady(),
    'pull_enabled' => MedodsConfig::pullEnabled(),
    'push_enabled' => MedodsConfig::pushEnabled(),
    'appointment_sot' => MedodsConfig::appointmentSot(),
    'data_scope' => MedodsConfig::configuredScope(),
    'effective_scope' => MedodsConfig::effectiveScope(),
    'last_refs' => MedodsSyncStateRepository::get('import_refs'),
    'last_clients' => MedodsSyncStateRepository::get('import_clients'),
    'last_schedule' => MedodsSyncStateRepository::get('import_schedule'),
], 'layout', 'medods');
