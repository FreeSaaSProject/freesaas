<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$respond = static function (int $http, array $payload): void {
    http_response_code($http);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
};

// Auth: shared ingest secret (X-Google-Ads-Secret) OR platform agent token (AgentAuth header / Bearer).
$given = trim((string)($_SERVER['HTTP_X_GOOGLE_ADS_SECRET'] ?? ''));
$secret = GoogleAdsConfig::ingestSecret();
$authed = $secret !== '' && $given !== '' && hash_equals($secret, $given);
if (!$authed && AgentAuth::isConfigured()) {
    $tok = AgentAuth::providedToken();
    $authed = $tok !== '' && hash_equals(AgentAuth::configuredToken(), $tok);
}
if (!$authed) {
    $respond(403, ['ok' => false, 'error' => 'invalid_secret']);
}

$payload = json_decode((string)file_get_contents('php://input'), true);
if (!is_array($payload)) {
    $respond(400, ['ok' => false, 'error' => 'invalid_json']);
}
// One object, or a list of objects.
$rows = isset($payload['account_id']) ? [$payload] : array_values(array_filter($payload, 'is_array'));
if ($rows === [] || count($rows) > 100) {
    $respond(400, ['ok' => false, 'error' => 'bad_rows']);
}

$saved = 0;
$errors = [];
foreach ($rows as $i => $row) {
    $account = GoogleAdsRepository::resolveAccount($row['account_id'] ?? '');
    if ($account === null) {
        $errors[] = ['row' => $i, 'error' => 'account_not_found'];
        continue;
    }
    if (empty($account['ENABLED'])) {
        $errors[] = ['row' => $i, 'error' => 'account_disabled'];
        continue;
    }
    $r = GoogleAdsRepository::upsertMonth(
        (int)$account['ID'],
        (string)($row['year_month'] ?? ''),
        $row['spend'] ?? '',
        $row['clicks'] ?? 0,
        $row['impressions'] ?? 0,
        'script'
    );
    if (!empty($r['ok'])) {
        $saved++;
    } else {
        $errors[] = ['row' => $i, 'error' => (string)($r['error'] ?? 'error')];
    }
}

$ok = $saved > 0 && $errors === [];
$http = $ok ? 200 : ($saved > 0 ? 207 : (($errors[0]['error'] ?? '') === 'account_not_found' ? 404 : 422));
$respond($http, ['ok' => $ok, 'saved' => $saved, 'errors' => $errors]);
