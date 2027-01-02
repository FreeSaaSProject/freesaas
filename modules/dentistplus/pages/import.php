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
        $report = DentistPlusRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = DentistPlusClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = DentistPlusScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = DentistPlusWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = DentistPlusPaymentsImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = DentistPlusOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('dentistplus.import.done');
        } else {
            $error = t('dentistplus.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => DentistPlusConfig::apiReady(),
        'pull_enabled' => DentistPlusConfig::pullEnabled(),
        'push_enabled' => DentistPlusConfig::pushEnabled(),
        'appointment_sot' => DentistPlusConfig::appointmentSot(),
        'data_scope' => DentistPlusConfig::configuredScope(),
        'effective_scope' => DentistPlusConfig::effectiveScope(),
        'last_refs' => DentistPlusSyncStateRepository::get('import_refs'),
        'last_clients' => DentistPlusSyncStateRepository::get('import_clients'),
        'last_schedule' => DentistPlusSyncStateRepository::get('import_schedule'),
        'last_workweeks' => DentistPlusSyncStateRepository::get('import_workweeks'),
        'last_payments' => DentistPlusSyncStateRepository::get('import_payments'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('dentistplus.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('dentistplus.menu.status'), 'href' => '/dentistplus'],
        ['label' => t('dentistplus.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => DentistPlusConfig::apiReady(),
    'pull_enabled' => DentistPlusConfig::pullEnabled(),
    'push_enabled' => DentistPlusConfig::pushEnabled(),
    'appointment_sot' => DentistPlusConfig::appointmentSot(),
    'data_scope' => DentistPlusConfig::configuredScope(),
    'effective_scope' => DentistPlusConfig::effectiveScope(),
    'last_refs' => DentistPlusSyncStateRepository::get('import_refs'),
    'last_clients' => DentistPlusSyncStateRepository::get('import_clients'),
    'last_schedule' => DentistPlusSyncStateRepository::get('import_schedule'),
], 'layout', 'dentistplus');
