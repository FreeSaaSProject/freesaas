<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
    if ($action === 'ping') {
        if (!InfodentConfig::apiReady()) {
            if ($wantsJson) {
                AgentHttp::error('api config incomplete — POST /infodent/settings first', 400, [
                    'setup' => InfodentConfig::agentSetup(),
                ]);
                return;
            }
        } else {
            $res = InfodentApiClient::ping();
            InfodentSyncStateRepository::mark(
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
                    'setup' => InfodentConfig::agentSetup(),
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
    'pull_enabled' => InfodentConfig::pullEnabled(),
    'push_enabled' => InfodentConfig::pushEnabled(),
    'appointment_sot' => InfodentConfig::appointmentSot(),
    'transport' => InfodentConfig::transport(),
    'clinic_host' => InfodentConfig::clinicHost(),
    'api_ready' => InfodentConfig::apiReady(),
    'bi_enabled' => InfodentConfig::biEnabled(),
    'keep_identity' => InfodentConfig::keepIdentity(),
    'keep_clinical' => InfodentConfig::keepClinical(),
    'ledger_ready' => InfodentConfig::ledgerReady(),
    'worker_token_configured' => InfodentConfig::workerTokenConfigured(),
    'outbox_pending' => InfodentOutboxRepository::pendingCount(),
    'map_counts' => InfodentIdMapRepository::countsByEntity(),
    'jobs' => InfodentSyncStateRepository::all(),
    'setup' => InfodentConfig::agentSetup(),
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('infodent.status.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('infodent.menu.status'), 'current' => true],
    ]),
    'payload' => $payload,
], 'layout', 'infodent');
