<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!ArchimedConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /archimed/settings first', 400, [
                    'setup' => ArchimedConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = ArchimedApiClient::ping();
            ArchimedSyncStateRepository::mark(
                'ping',
                !empty($res['ok']),
                (string)($res['error'] ?? ''),
                ['count' => (int)($res['count'] ?? 0), 'via' => 'session']
            );
            if ($wantsJson) {
                if (empty($res['ok'])) {
                    AgentHttp::error((string)($res['error'] ?? 'ping failed'), 502, ['detail' => $res]);
                    return;
                }
                AgentHttp::emit([
                    'ok' => true,
                    'action' => 'ping',
                    'count' => (int)($res['count'] ?? 0),
                    'setup' => ArchimedConfig::agentSetup(),
                ]);
                return;
            }
        }
    } elseif ($wantsJson) {
        AgentHttp::error('unknown action; use action=ping', 400);
        return;
    }
}

$payload = [
    'ok' => true,
    'pull_enabled' => ArchimedConfig::pullEnabled(),
    'push_enabled' => ArchimedConfig::pushEnabled(),
    'appointment_sot' => ArchimedConfig::appointmentSot(),
    'data_scope' => ArchimedConfig::configuredScope(),
    'effective_scope' => ArchimedConfig::effectiveScope(),
    'pseudonymized' => ArchimedConfig::pseudonymized(),
    'transport' => ArchimedConfig::transport(),
    'connection_code' => ArchimedConfig::connectionCode(),
    'api_ready' => ArchimedConfig::apiReady(),
    'ledger_ready' => ArchimedConfig::ledgerReady(),
    'worker_token_configured' => ArchimedConfig::workerTokenConfigured(),
    'outbox_pending' => ArchimedOutboxRepository::pendingCount(),
    'map_counts' => ArchimedIdMapRepository::countsByEntity(),
    'jobs' => ArchimedSyncStateRepository::all(),
    'setup' => ArchimedConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('archimed.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('archimed.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'archimed');
