<?php
declare(strict_types=1);

$id = AppearanceConfig::safeId((string)Router::param('id'));
$file = basename(str_replace('\\', '/', (string)Router::param('file')));
$path = AppearancePacks::assetPath($id, $file);
if ($path === '') {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Not found';
    return;
}

$ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
$types = [
    'css' => 'text/css; charset=UTF-8',
    'js' => 'application/javascript; charset=UTF-8',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'svg' => 'image/svg+xml',
    'woff2' => 'font/woff2',
    'woff' => 'font/woff',
];
header('Content-Type: ' . ($types[$ext] ?? 'application/octet-stream'));
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
readfile($path);
