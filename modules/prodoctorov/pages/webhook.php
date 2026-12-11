<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$providedSecret = $_SERVER['HTTP_X_PRODOCTOROV_SECRET']
    ?? $_SERVER['HTTP_X_MEDFLEX_SECRET']
    ?? ($_GET['secret'] ?? null);

if (!ProdoctorovBookingHandler::verifySecret(is_string($providedSecret) ? $providedSecret : null)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'invalid webhook secret'], JSON_UNESCAPED_UNICODE);
    exit;
}

$raw = request_raw_body();
$decoded = $raw !== '' ? json_decode($raw, true) : $_POST;
if (!is_array($decoded)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid json payload'], JSON_UNESCAPED_UNICODE);
    exit;
}

$result = ProdoctorovBookingHandler::handle($decoded);
http_response_code((int)$result['status']);
echo json_encode([
    'ok' => $result['ok'],
    'data' => $result['data'],
    'error' => $result['error'] ?? null,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
