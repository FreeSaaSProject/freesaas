<?php
declare(strict_types=1);

/**
 * Public client-facing document review & acknowledgement page (/documents/s/{token}).
 * Never serves medical kinds (medcard_*); void or expired links return 404/410.
 */
$token = strtolower(trim((string)(Router::param('token') ?? '')));
$row = DocsInstancesRepository::findByShareToken($token);
if ($row === null || DocsDefsRepository::isMedicalKind((string)$row['kind']) || (string)$row['status'] === 'void') {
    http_response_code(404);
    View::render('error', ['title' => t('core.common.not_found'), 'message' => t('docs.share.not_found')], 'layout_auth');
    return;
}
if ((int)$row['share_expire'] > 0 && (int)$row['share_expire'] < time()) {
    http_response_code(410);
    View::render('error', ['title' => t('docs.share.expired_title'), 'message' => t('docs.share.expired')], 'layout_auth');
    return;
}

$error = '';
$message = !empty($_GET['acked']) ? t('docs.share.ack_ok') : '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $ackName = trim((string)($_POST['ack_name'] ?? ''));
    $ackNote = trim((string)($_POST['ack_note'] ?? ''));
    if ($ackName === '') {
        $error = t('docs.share.err.name_required');
    } else {
        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim((string)($parts[0] ?? $ip));
        }
        DocsInstancesRepository::recordClientAck((int)$row['id'], $ackName, $ip, $ackNote);
        redirect('/documents/s/' . rawurlencode($token) . '?acked=1');
        return;
    }
}

$html = (string)$row['status'] === 'printed' && trim((string)$row['print_snapshot']) !== ''
    ? (string)$row['print_snapshot']
    : DocsRender::render($row);

View::render('share', [
    'title' => (string)$row['def_name'] . ' #' . (int)$row['id'],
    'row' => $row,
    'html' => $html,
    'isDraft' => (string)$row['status'] !== 'printed',
    'error' => $error,
    'message' => $message,
], 'layout_auth', 'docs');
