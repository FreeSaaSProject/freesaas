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
        $report = AdentaRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = AdentaClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = AdentaScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = AdentaWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = AdentaPaymentsImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = AdentaOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('adenta.import.done');
        } else {
            $error = t('adenta.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => AdentaConfig::apiReady(),
        'pull_enabled' => AdentaConfig::pullEnabled(),
        'push_enabled' => AdentaConfig::pushEnabled(),
        'appointment_sot' => AdentaConfig::appointmentSot(),
        'data_scope' => AdentaConfig::configuredScope(),
        'effective_scope' => AdentaConfig::effectiveScope(),
        'last_refs' => AdentaSyncStateRepository::get('import_refs'),
        'last_clients' => AdentaSyncStateRepository::get('import_clients'),
        'last_schedule' => AdentaSyncStateRepository::get('import_schedule'),
        'last_workweeks' => AdentaSyncStateRepository::get('import_workweeks'),
        'last_payments' => AdentaSyncStateRepository::get('import_payments'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('adenta.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('adenta.menu.status'), 'href' => '/adenta'],
        ['label' => t('adenta.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => AdentaConfig::apiReady(),
    'pull_enabled' => AdentaConfig::pullEnabled(),
    'push_enabled' => AdentaConfig::pushEnabled(),
    'appointment_sot' => AdentaConfig::appointmentSot(),
    'data_scope' => AdentaConfig::configuredScope(),
    'effective_scope' => AdentaConfig::effectiveScope(),
    'last_refs' => AdentaSyncStateRepository::get('import_refs'),
    'last_clients' => AdentaSyncStateRepository::get('import_clients'),
    'last_schedule' => AdentaSyncStateRepository::get('import_schedule'),
], 'layout', 'adenta');
