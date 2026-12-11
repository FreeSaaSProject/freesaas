<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$expected = YandexMapsConfig::webhookSecret();
$given = trim((string)($_SERVER['HTTP_X_YANDEX_MAPS_SECRET'] ?? $_SERVER['HTTP_X_WEBHOOK_SECRET'] ?? ''));
if ($expected === '' || !hash_equals($expected, $given)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'invalid_secret']);
    exit;
}

$raw = (string)file_get_contents('php://input');
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid_json']);
    exit;
}

$res = YandexBookingHandler::handleWebhook($payload);
http_response_code((int)($res['status'] ?? 200));
echo json_encode($res, JSON_UNESCAPED_UNICODE);
exit;
