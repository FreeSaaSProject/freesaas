<?php
declare(strict_types=1);

/**
 * Public webhook: POST /intake/hook/{code}
 * Auth: header X-Intake-Secret or ?secret= (per-source secret). No session, no CSRF.
 */
$reply = static function (int $status, array $body): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
};

$code = (string)(Router::param('code') ?? '');
$source = IntakeSourcesRepository::findByCode($code);
if ($source === null || (int)$source['enabled'] !== 1) {
    $reply(404, ['ok' => false, 'error' => 'unknown_source']);
}

$given = trim((string)($_SERVER['HTTP_X_INTAKE_SECRET'] ?? ''));
if ($given === '') {
    $given = trim((string)($_GET['secret'] ?? ''));
}
$expected = (string)$source['secret'];
if ($expected === '' || $given === '' || !hash_equals($expected, $given)) {
    $reply(403, ['ok' => false, 'error' => 'invalid_secret']);
}

$raw = request_raw_body();
if (strlen($raw) > 262144) {
    $reply(413, ['ok' => false, 'error' => 'payload_too_large']);
}
$payload = [];
$trimmed = ltrim($raw);
if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
    $json = json_decode($raw, true);
    if (!is_array($json)) {
        $reply(400, ['ok' => false, 'error' => 'invalid_json']);
    }
    // A single-object list ([{...}]) is accepted; the first object wins.
    $payload = array_is_list($json) ? (is_array($json[0] ?? null) ? $json[0] : []) : $json;
} else {
    $payload = is_array($_POST) ? $_POST : [];
}
$query = is_array($_GET) ? $_GET : [];
unset($query['secret'], $payload['secret']);

$res = IntakeProcessor::accept($source, $payload, $query);
$body = ['ok' => $res['ok'], 'request_id' => $res['request_id']];
if ($res['ok']) {
    $body['deal_id'] = $res['deal_id'];
    $body['client_id'] = $res['client_id'];
} else {
    $body['error'] = $res['error'];
}
$reply($res['status'], $body);
