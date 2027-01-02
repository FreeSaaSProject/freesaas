<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!MedeskConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /medesk/settings first', 400, [
                    'setup' => MedeskConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = MedeskApiClient::ping();
            MedeskSyncStateRepository::mark(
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
                    'setup' => MedeskConfig::agentSetup(),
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
    'pull_enabled' => MedeskConfig::pullEnabled(),
    'push_enabled' => MedeskConfig::pushEnabled(),
    'appointment_sot' => MedeskConfig::appointmentSot(),
    'data_scope' => MedeskConfig::configuredScope(),
    'effective_scope' => MedeskConfig::effectiveScope(),
    'pseudonymized' => MedeskConfig::pseudonymized(),
    'transport' => MedeskConfig::transport(),
    'connection_code' => MedeskConfig::connectionCode(),
    'api_ready' => MedeskConfig::apiReady(),
    'ledger_ready' => MedeskConfig::ledgerReady(),
    'worker_token_configured' => MedeskConfig::workerTokenConfigured(),
    'outbox_pending' => MedeskOutboxRepository::pendingCount(),
    'map_counts' => MedeskIdMapRepository::countsByEntity(),
    'jobs' => MedeskSyncStateRepository::all(),
    'setup' => MedeskConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('medesk.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('medesk.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'medesk');
