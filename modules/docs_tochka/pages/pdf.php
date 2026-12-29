<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$kind = (string)($_GET['kind'] ?? 'invoice');
$wantsJson = AgentHttp::wantsJson();
$res = DocsTochkaPush::pdf($id, $kind);

if ($wantsJson) {
    if (!$res['ok']) {
        AgentHttp::error((string)($res['error'] ?? 'error'), 400);
        return;
    }
    AgentHttp::emit([
        'ok' => true,
        'filename' => $res['filename'],
        'mime' => 'application/pdf',
        'content_base64' => base64_encode((string)$res['pdf']),
    ]);
    return;
}
if (!$res['ok']) {
    DocsTochkaPush::finish($id, $res, '');
    return;
}

header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $res['filename'] . '"');
header('Content-Length: ' . strlen((string)$res['pdf']));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
echo $res['pdf'];
