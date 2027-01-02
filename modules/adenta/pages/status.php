<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!AdentaConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /adenta/settings first', 400, [
                    'setup' => AdentaConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = AdentaApiClient::ping();
            AdentaSyncStateRepository::mark(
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
                    'setup' => AdentaConfig::agentSetup(),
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
    'pull_enabled' => AdentaConfig::pullEnabled(),
    'push_enabled' => AdentaConfig::pushEnabled(),
    'appointment_sot' => AdentaConfig::appointmentSot(),
    'data_scope' => AdentaConfig::configuredScope(),
    'effective_scope' => AdentaConfig::effectiveScope(),
    'pseudonymized' => AdentaConfig::pseudonymized(),
    'transport' => AdentaConfig::transport(),
    'connection_code' => AdentaConfig::connectionCode(),
    'api_ready' => AdentaConfig::apiReady(),
    'integration_key_configured' => AdentaConfig::integrationKeyConfigured(),
    'service_url' => AdentaConfig::serviceUrl(),
    'journal_received_at' => AdentaJournalRepository::receivedAt(),
    'ledger_ready' => AdentaConfig::ledgerReady(),
    'worker_token_configured' => AdentaConfig::workerTokenConfigured(),
    'outbox_pending' => AdentaOutboxRepository::pendingCount(),
    'map_counts' => AdentaIdMapRepository::countsByEntity(),
    'jobs' => AdentaSyncStateRepository::all(),
    'setup' => AdentaConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('adenta.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('adenta.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'adenta');
