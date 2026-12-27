<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$thumb = !empty($GLOBALS['media_serve_thumb']);
$row = MediaAttachmentsRepository::find($id);
if ($row === null) {
    http_response_code(404);
    echo t('media.err.not_found', ['id' => $id]);
    return;
}
if (!MediaAcl::canAccessAttachment($row)) {
    if ((int)($row['visibility'] ?? 0) === MediaAttachmentsRepository::OWNER_ONLY) {
        // Same answer as for a missing file: existence is not disclosed.
        http_response_code(404);
        echo t('media.err.not_found', ['id' => $id]);
        return;
    }
    http_response_code(403);
    echo t('media.err.forbidden');
    return;
}

$rel = $thumb
    ? (string)($row['thumb_path'] ?? '')
    : (string)($row['storage_path'] ?? '');
if ($rel === '' && $thumb) {
    $rel = (string)($row['storage_path'] ?? '');
}
if ($rel === '') {
    http_response_code(404);
    echo t('media.err.file_missing');
    return;
}

try {
    $store = MediaStore::make();
    $path = $store->materialize($rel);
} catch (Throwable $e) {
    http_response_code(404);
    echo t('media.err.file_missing');
    return;
}

$thumb = $thumb && (string)($row['thumb_path'] ?? '') !== '';
$mime = $thumb ? 'image/jpeg' : ((string)($row['mime'] ?? '') ?: 'image/jpeg');
// Only types a browser cannot execute open in place; HTML, SVG and the rest are downloaded.
$inline = preg_match('~^(image/(jpeg|jpg|png|webp|gif)|application/pdf|text/plain|audio/[\w.+-]+|video/[\w.+-]+)$~', $mime) === 1;
$name = (string)($row['original_name'] ?? '');
$name = trim(substr((string)strrchr('/' . $name, '/'), 1)) ?: 'file-' . $id;
header('Content-Type: ' . ($inline ? $mime . ($mime === 'text/plain' ? '; charset=utf-8' : '') : 'application/octet-stream'));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
$size = (int)filesize($path);
$from = 0;
$to = $size - 1;
if (preg_match('/^bytes=(\d*)-(\d*)$/', (string)($_SERVER['HTTP_RANGE'] ?? ''), $m) && $m[1] . $m[2] !== '' && $size > 0) {
    // Players ask for parts of audio and video.
    $from = $m[1] === '' ? max(0, $size - (int)$m[2]) : (int)$m[1];
    $to = $m[1] === '' || $m[2] === '' ? $to : min($to, (int)$m[2]);
    if ($from > $to) {
        http_response_code(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes {$from}-{$to}/{$size}");
}
header('Accept-Ranges: bytes');
header('Content-Length: ' . ($to - $from + 1));
$h = fopen($path, 'rb');
if ($h !== false) {
    fseek($h, $from);
    for ($left = $to - $from + 1; $left > 0 && !feof($h); $left -= strlen($part)) {
        $part = (string)fread($h, min(1 << 18, $left));
        echo $part;
    }
    fclose($h);
}
if ($store->isTempMaterialized($path) && is_file($path)) {
    @unlink($path);
}
exit;
