<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$asset = SocialAssetStore::find($id);
if ($asset === null) {
    http_response_code(404);
    echo t('social.err.not_found');
    return;
}
$abs = SocialAssetStore::absolutePath((string)$asset['storage_path']);
if (!is_file($abs)) {
    http_response_code(404);
    echo t('social.err.not_found');
    return;
}
$mime = (string)$asset['mime'];
if ($mime === '') {
    $mime = 'application/octet-stream';
}
$size = (int)$asset['bytes'];
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)$size);
header('Accept-Ranges: bytes');
header('Cache-Control: private, max-age=3600');
$range = (string)($_SERVER['HTTP_RANGE'] ?? '');
if ($range !== '' && preg_match('/bytes=(\d+)-(\d*)/', $range, $m)) {
    $start = (int)$m[1];
    $end = $m[2] !== '' ? (int)$m[2] : ($size - 1);
    $end = min($end, $size - 1);
    if ($start > $end) {
        http_response_code(416);
        return;
    }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    header('Content-Length: ' . (string)($end - $start + 1));
    $fh = fopen($abs, 'rb');
    if ($fh === false) {
        return;
    }
    fseek($fh, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fh)) {
        $chunk = fread($fh, min(1024 * 1024, $left));
        if ($chunk === false || $chunk === '') {
            break;
        }
        echo $chunk;
        $left -= strlen($chunk);
    }
    fclose($fh);
    return;
}
readfile($abs);
