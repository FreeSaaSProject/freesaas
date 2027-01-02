<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!SqnsConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /sqns/settings first', 400, [
                    'setup' => SqnsConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = SqnsApiClient::ping();
            SqnsSyncStateRepository::mark(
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
                    'setup' => SqnsConfig::agentSetup(),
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
    'pull_enabled' => SqnsConfig::pullEnabled(),
    'push_enabled' => SqnsConfig::pushEnabled(),
    'appointment_sot' => SqnsConfig::appointmentSot(),
    'data_scope' => SqnsConfig::configuredScope(),
    'effective_scope' => SqnsConfig::effectiveScope(),
    'pseudonymized' => SqnsConfig::pseudonymized(),
    'transport' => SqnsConfig::transport(),
    'connection_code' => SqnsConfig::connectionCode(),
    'api_ready' => SqnsConfig::apiReady(),
    'ledger_ready' => SqnsConfig::ledgerReady(),
    'worker_token_configured' => SqnsConfig::workerTokenConfigured(),
    'webhook_token_configured' => SqnsConfig::webhookTokenConfigured(),
    'outbox_pending' => SqnsOutboxRepository::pendingCount(),
    'map_counts' => SqnsIdMapRepository::countsByEntity(),
    'jobs' => SqnsSyncStateRepository::all(),
    'setup' => SqnsConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('sqns.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sqns.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'sqns');
