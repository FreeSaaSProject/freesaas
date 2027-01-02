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
        $report = SqnsRefsImporter::run($dryRun);
    } elseif ($action === 'clients') {
        $report = SqnsClientsImporter::run($dryRun);
    } elseif ($action === 'schedule') {
        $report = SqnsScheduleImporter::run($dryRun);
    } elseif ($action === 'workweeks') {
        $report = SqnsWorkweeksImporter::run($dryRun);
    } elseif ($action === 'payments') {
        $report = SqnsPaymentsImporter::run($dryRun);
    } elseif ($action === 'outbox') {
        $report = SqnsOutboxPusher::flush(50);
    } else {
        $error = 'unknown action';
    }
    if ($report !== null) {
        if (!empty($report['ok'])) {
            $message = t('sqns.import.done');
        } else {
            $error = t('sqns.import.failed') . ': ' . (string)($report['error'] ?? $report['message'] ?? '');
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
        'api_ready' => SqnsConfig::apiReady(),
        'pull_enabled' => SqnsConfig::pullEnabled(),
        'push_enabled' => SqnsConfig::pushEnabled(),
        'appointment_sot' => SqnsConfig::appointmentSot(),
        'data_scope' => SqnsConfig::configuredScope(),
        'effective_scope' => SqnsConfig::effectiveScope(),
        'last_refs' => SqnsSyncStateRepository::get('import_refs'),
        'last_clients' => SqnsSyncStateRepository::get('import_clients'),
        'last_schedule' => SqnsSyncStateRepository::get('import_schedule'),
        'last_workweeks' => SqnsSyncStateRepository::get('import_workweeks'),
        'last_payments' => SqnsSyncStateRepository::get('import_payments'),
        'report' => $report,
    ]);
    return;
}

View::render('import', [
    'title' => t('sqns.import.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sqns.menu.status'), 'href' => '/sqns'],
        ['label' => t('sqns.menu.import'), 'current' => true],
    ]),
    'message' => $message,
    'error' => $error,
    'report' => $report,
    'api_ready' => SqnsConfig::apiReady(),
    'pull_enabled' => SqnsConfig::pullEnabled(),
    'push_enabled' => SqnsConfig::pushEnabled(),
    'appointment_sot' => SqnsConfig::appointmentSot(),
    'data_scope' => SqnsConfig::configuredScope(),
    'effective_scope' => SqnsConfig::effectiveScope(),
    'last_refs' => SqnsSyncStateRepository::get('import_refs'),
    'last_clients' => SqnsSyncStateRepository::get('import_clients'),
    'last_schedule' => SqnsSyncStateRepository::get('import_schedule'),
], 'layout', 'sqns');
