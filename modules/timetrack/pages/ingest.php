<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$device = TimetrackDeviceAuth::authenticate();
if ($device === null) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'invalid_device_token']);
    return;
}

$raw = file_get_contents('php://input');
$data = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_json']);
    return;
}

$events = $data['events'] ?? null;
if (!is_array($events)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'events_array_required']);
    return;
}

if (count($events) > TimetrackIngest::MAX_BATCH) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'batch_too_large', 'max' => TimetrackIngest::MAX_BATCH]);
    return;
}

try {
    $res = TimetrackIngest::ingestBatch($device, $events);
    echo json_encode([
        'ok' => true,
        'accepted_ids' => $res['accepted_ids'],
        'duplicate_ids' => $res['duplicate_ids'],
        'rejected' => $res['rejected'],
        'touched_chats' => $res['touched_chats'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    TimetrackDeviceAuth::recordIngestResult((int)$device['ID'], 0, $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'ingest_failed']);
}
