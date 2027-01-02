<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!MedodsConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /medods/settings first', 400, [
                    'setup' => MedodsConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = MedodsApiClient::ping();
            MedodsSyncStateRepository::mark(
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
                    'setup' => MedodsConfig::agentSetup(),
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
    'pull_enabled' => MedodsConfig::pullEnabled(),
    'push_enabled' => MedodsConfig::pushEnabled(),
    'appointment_sot' => MedodsConfig::appointmentSot(),
    'data_scope' => MedodsConfig::configuredScope(),
    'effective_scope' => MedodsConfig::effectiveScope(),
    'pseudonymized' => MedodsConfig::pseudonymized(),
    'transport' => MedodsConfig::transport(),
    'connection_code' => MedodsConfig::connectionCode(),
    'api_ready' => MedodsConfig::apiReady(),
    'ledger_ready' => MedodsConfig::ledgerReady(),
    'worker_token_configured' => MedodsConfig::workerTokenConfigured(),
    'outbox_pending' => MedodsOutboxRepository::pendingCount(),
    'map_counts' => MedodsIdMapRepository::countsByEntity(),
    'jobs' => MedodsSyncStateRepository::all(),
    'setup' => MedodsConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('medods.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('medods.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'medods');
