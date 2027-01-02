<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!DentistPlusConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /dentistplus/settings first', 400, [
                    'setup' => DentistPlusConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = DentistPlusApiClient::ping();
            DentistPlusSyncStateRepository::mark(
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
                    'setup' => DentistPlusConfig::agentSetup(),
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
    'pull_enabled' => DentistPlusConfig::pullEnabled(),
    'push_enabled' => DentistPlusConfig::pushEnabled(),
    'appointment_sot' => DentistPlusConfig::appointmentSot(),
    'data_scope' => DentistPlusConfig::configuredScope(),
    'effective_scope' => DentistPlusConfig::effectiveScope(),
    'pseudonymized' => DentistPlusConfig::pseudonymized(),
    'transport' => DentistPlusConfig::transport(),
    'connection_code' => DentistPlusConfig::connectionCode(),
    'api_ready' => DentistPlusConfig::apiReady(),
    'ledger_ready' => DentistPlusConfig::ledgerReady(),
    'worker_token_configured' => DentistPlusConfig::workerTokenConfigured(),
    'outbox_pending' => DentistPlusOutboxRepository::pendingCount(),
    'map_counts' => DentistPlusIdMapRepository::countsByEntity(),
    'jobs' => DentistPlusSyncStateRepository::all(),
    'setup' => DentistPlusConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('dentistplus.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('dentistplus.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'dentistplus');
