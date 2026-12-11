<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$authHeader = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$bearer = preg_match('/^Bearer\s+(.+)$/i', $authHeader, $m) ? trim($m[1]) : null;
$providedToken = $_SERVER['HTTP_X_SBERZDOROVYE_TOKEN']
    ?? $bearer
    ?? ($_GET['token'] ?? null);

if (!SberzdorovyeApiHandler::verifyToken(is_string($providedToken) ? $providedToken : null)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'invalid api token'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = (string)Router::param('action', '');
$params = $_GET;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $raw = request_raw_body();
    if ($raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $params = array_merge($params, $decoded);
        }
    } else {
        $params = array_merge($params, $_POST);
    }
}

$result = SberzdorovyeApiHandler::dispatch($action, $params);
http_response_code((int)$result['status']);
echo json_encode([
    'ok' => $result['ok'],
    'data' => $result['data'],
    'error' => $result['error'] ?? null,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
exit;
