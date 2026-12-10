<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$device = TimetrackDeviceAuth::authenticate();
if ($device === null) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'invalid_device_token']);
    return;
}

echo json_encode([
    'ok' => true,
    'device_id' => (string)$device['DEVICE_ID'],
    'user_id' => (int)$device['USER_ID'],
    'source' => (string)$device['SOURCE'],
    'send_titles' => (int)$device['SEND_TITLES'] === 1,
    'events_accepted' => (int)$device['EVENTS_ACCEPTED'],
    'last_ingest_at' => $device['LAST_INGEST_AT'] ?? null,
    'server_time_utc' => gmdate('Y-m-d\TH:i:s\Z'),
], JSON_UNESCAPED_UNICODE);
