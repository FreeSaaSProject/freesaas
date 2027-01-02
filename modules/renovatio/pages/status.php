<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!RenovatioConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /renovatio/settings first', 400, [
                    'setup' => RenovatioConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = RenovatioApiClient::ping();
            RenovatioSyncStateRepository::mark(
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
                    'setup' => RenovatioConfig::agentSetup(),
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
    'pull_enabled' => RenovatioConfig::pullEnabled(),
    'push_enabled' => RenovatioConfig::pushEnabled(),
    'appointment_sot' => RenovatioConfig::appointmentSot(),
    'data_scope' => RenovatioConfig::configuredScope(),
    'effective_scope' => RenovatioConfig::effectiveScope(),
    'pseudonymized' => RenovatioConfig::pseudonymized(),
    'transport' => RenovatioConfig::transport(),
    'connection_code' => RenovatioConfig::connectionCode(),
    'api_ready' => RenovatioConfig::apiReady(),
    'ledger_ready' => RenovatioConfig::ledgerReady(),
    'worker_token_configured' => RenovatioConfig::workerTokenConfigured(),
    'outbox_pending' => RenovatioOutboxRepository::pendingCount(),
    'map_counts' => RenovatioIdMapRepository::countsByEntity(),
    'jobs' => RenovatioSyncStateRepository::all(),
    'setup' => RenovatioConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('renovatio.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('renovatio.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'renovatio');
