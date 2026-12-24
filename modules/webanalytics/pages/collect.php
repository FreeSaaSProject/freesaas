<?php
declare(strict_types=1);

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Cache-Control: no-store');

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? '')) === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$reply = static function (int $status, array $body): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

$raw = request_raw_body();
if (strlen($raw) > WebAnalyticsConfig::maxBodyBytes()) {
    $reply(413, ['ok' => false, 'error' => 'payload_too_large']);
}
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    $reply(400, ['ok' => false, 'error' => 'invalid_json']);
}
if (!WebAnalyticsRepository::ready()) {
    $reply(503, ['ok' => false, 'error' => 'schema_missing']);
}
$res = WebAnalyticsCollect::accept($payload, WebAnalyticsCollect::originHostFromRequest());
if (($res['status'] ?? 500) === 204) {
    http_response_code(204);
    exit;
}
$reply((int)$res['status'], [
    'ok' => !empty($res['ok']),
    'accepted' => (int)($res['accepted'] ?? 0),
    'error' => $res['error'] ?? null,
]);
