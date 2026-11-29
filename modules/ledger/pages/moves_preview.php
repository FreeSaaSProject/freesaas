<?php
declare(strict_types=1);

/**
 * Live, side-effect-free hints for the move form: subscribers of `ledger.moves.preview`
 * contribute HTML chunks / warnings for the numbers currently typed (nothing is saved).
 */
header('Content-Type: application/json; charset=utf-8');

$id = max(0, (int)($_GET['id'] ?? 0));
$existing = $id > 0 ? LedgerMovesRepository::find($id) : null;
if ($existing !== null && (int)$existing['deleted'] > 0) {
    $existing = null;
}
$typeId = (int)($_GET['type_id'] ?? 0);
$type = $typeId > 0 ? AccountMoveTypesRepository::find($typeId) : null;
$dtRaw = trim((string)($_GET['dt'] ?? ''));
$dt = $dtRaw === '' ? time() : (ctype_digit($dtRaw) ? (int)$dtRaw : (int)(strtotime(str_replace('T', ' ', $dtRaw)) ?: time()));

$data = [
    'account_id' => (int)($_GET['account_id'] ?? 0),
    'type_id' => $typeId,
    'direction' => (int)($_GET['direction'] ?? 0),
    'summ' => money_parse((string)($_GET['summ'] ?? '0')),
    'dt' => $dt,
];

$html = '';
$warnings = [];
if (is_array($type) && $data['summ'] > 0) {
    $payload = EventBus::emit('ledger.moves.preview', [
        'id' => $id,
        'existing' => $existing,
        'type' => $type,
        'data' => $data,
        'html' => [],
        'warnings' => [],
    ]);
    foreach ((array)($payload['html'] ?? []) as $chunk) {
        if (is_string($chunk) && $chunk !== '') {
            $html .= $chunk;
        }
    }
    foreach ((array)($payload['warnings'] ?? []) as $w) {
        if (is_string($w) && $w !== '') {
            $warnings[] = $w;
        }
    }
}

echo json_encode(['ok' => true, 'html' => $html, 'warnings' => $warnings], JSON_UNESCAPED_UNICODE);
