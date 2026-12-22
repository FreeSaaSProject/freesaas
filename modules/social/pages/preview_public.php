<?php
declare(strict_types=1);

/**
 * Public preview by share link (`/social/preview/{token}`), no login.
 * Read-only: shows the CURRENT SAVED revision of the one post bound to the token. Invalid, expired and
 * forged tokens look identical (404). Never indexed, never cached, never leaks a referrer.
 */
header('Cache-Control: no-store, no-cache, must-revalidate, private');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('Content-Type: text/html; charset=utf-8');
if (Auth::userId() === 0 && !headers_sent()) {
    // Anonymous share-link visit: do not hand out an (empty) session cookie.
    header_remove('Set-Cookie');
}

$notFound = static function (): void {
    http_response_code(404);
    echo '<!doctype html><html><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow,noarchive">'
        . '<meta name="referrer" content="no-referrer"><title>404</title></head><body><p>'
        . e(t('social.preview.link_gone')) . '</p></body></html>';
};

$link = SocialPreviewTokens::resolve((string)(Router::param('token') ?? ''));
if ($link === null) {
    $notFound();

    return;
}

try {
    $preview = SocialPreview::forPost($link['post_id'], $link['channel_id'] > 0 ? ['channel_id' => $link['channel_id']] : []);
} catch (Throwable $e) {
    $notFound();

    return;
}

if (($preview['mode'] ?? '') === 'frame') {
    // Full storefront document (real theme + host locale), already noindex / without canonical.
    echo (string)$preview['html'];

    return;
}

echo SocialPreview::capture('public_page', ['preview' => $preview, 'expires_at' => $link['expires_at']]);
