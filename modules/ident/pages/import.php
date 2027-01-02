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
        $report = IdentRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = IdentClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = IdentScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = IdentWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = IdentPaymentsImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = IdentOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('ident.import.done');
        } else {
            $error = t('ident.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => IdentConfig::apiReady(),
        'pull_enabled' => IdentConfig::pullEnabled(),
        'push_enabled' => IdentConfig::pushEnabled(),
        'appointment_sot' => IdentConfig::appointmentSot(),
        'data_scope' => IdentConfig::configuredScope(),
        'effective_scope' => IdentConfig::effectiveScope(),
        'last_refs' => IdentSyncStateRepository::get('import_refs'),
        'last_clients' => IdentSyncStateRepository::get('import_clients'),
        'last_schedule' => IdentSyncStateRepository::get('import_schedule'),
        'last_workweeks' => IdentSyncStateRepository::get('import_workweeks'),
        'last_payments' => IdentSyncStateRepository::get('import_payments'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('ident.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('ident.menu.status'), 'href' => '/ident'],
        ['label' => t('ident.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => IdentConfig::apiReady(),
    'pull_enabled' => IdentConfig::pullEnabled(),
    'push_enabled' => IdentConfig::pushEnabled(),
    'appointment_sot' => IdentConfig::appointmentSot(),
    'data_scope' => IdentConfig::configuredScope(),
    'effective_scope' => IdentConfig::effectiveScope(),
    'last_refs' => IdentSyncStateRepository::get('import_refs'),
    'last_clients' => IdentSyncStateRepository::get('import_clients'),
    'last_schedule' => IdentSyncStateRepository::get('import_schedule'),
], 'layout', 'ident');
