<?php
declare(strict_types=1);

RenovatioJobsAuth::assertToken();

$res = RenovatioApiClient::ping();
RenovatioSyncStateRepository::mark(
    'ping',
    !empty($res['ok']),
    (string)($res['error'] ?? ''),
    ['count' => (int)($res['count'] ?? 0)]
);

if (empty($res['ok'])) {
    AgentHttp::error((string)($res['error'] ?? 'ping failed'), 502, ['detail' => $res]);
    return;
}

AgentHttp::emit([
    'ok' => true,
    'job' => 'ping',
    'count' => (int)($res['count'] ?? 0),
    'transport' => RenovatioConfig::transport(),
]);
