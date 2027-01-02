<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!IdentConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /ident/settings first', 400, [
                    'setup' => IdentConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = IdentApiClient::ping();
            IdentSyncStateRepository::mark(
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
                    'setup' => IdentConfig::agentSetup(),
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
    'pull_enabled' => IdentConfig::pullEnabled(),
    'push_enabled' => IdentConfig::pushEnabled(),
    'appointment_sot' => IdentConfig::appointmentSot(),
    'data_scope' => IdentConfig::configuredScope(),
    'effective_scope' => IdentConfig::effectiveScope(),
    'pseudonymized' => IdentConfig::pseudonymized(),
    'transport' => IdentConfig::transport(),
    'connection_code' => IdentConfig::connectionCode(),
    'api_ready' => IdentConfig::apiReady(),
    'integration_key_configured' => IdentConfig::integrationKeyConfigured(),
    'service_url' => IdentConfig::serviceUrl(),
    'timetable_received_at' => IdentTimetableRepository::receivedAt(),
    'ledger_ready' => IdentConfig::ledgerReady(),
    'worker_token_configured' => IdentConfig::workerTokenConfigured(),
    'outbox_pending' => IdentOutboxRepository::pendingCount(),
    'map_counts' => IdentIdMapRepository::countsByEntity(),
    'jobs' => IdentSyncStateRepository::all(),
    'setup' => IdentConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('ident.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('ident.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'ident');
