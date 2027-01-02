<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!DentalproConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /dentalpro/settings first', 400, [
                    'setup' => DentalproConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = DentalproApiClient::ping();
            DentalproSyncStateRepository::mark(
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
                    'setup' => DentalproConfig::agentSetup(),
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
    'pull_enabled' => DentalproConfig::pullEnabled(),
    'push_enabled' => DentalproConfig::pushEnabled(),
    'appointment_sot' => DentalproConfig::appointmentSot(),
    'data_scope' => DentalproConfig::configuredScope(),
    'effective_scope' => DentalproConfig::effectiveScope(),
    'pseudonymized' => DentalproConfig::pseudonymized(),
    'transport' => DentalproConfig::transport(),
    'connection_code' => DentalproConfig::connectionCode(),
    'api_ready' => DentalproConfig::apiReady(),
    'ledger_ready' => DentalproConfig::ledgerReady(),
    'worker_token_configured' => DentalproConfig::workerTokenConfigured(),
    'outbox_pending' => DentalproOutboxRepository::pendingCount(),
    'map_counts' => DentalproIdMapRepository::countsByEntity(),
    'jobs' => DentalproSyncStateRepository::all(),
    'setup' => DentalproConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('dentalpro.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('dentalpro.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'dentalpro');
