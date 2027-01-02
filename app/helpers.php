<?php
declare(strict_types=1);

function e($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Translate UI chrome key (see app/I18n.php). */
function t(string $key, array $replace = []): string {
    return I18n::t($key, $replace);
}

/** Escape translated string for HTML text/attrs. */
function te(string $key, array $replace = []): string {
    return e(I18n::t($key, $replace));
}

/** Translated string as JSON literal, HTML-escaped for inline JS attributes (e.g. onsubmit="return confirm(<?= tj('key') ?>)"). */
function tj(string $key, array $replace = []): string {
    return e((string)json_encode(I18n::t($key, $replace), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
}

/** Alias of t(). */
function tf(string $key, array $replace = []): string {
    return I18n::t($key, $replace);
}

/** Plural UI string: catalog keys `{key}.one|.few|.many|.other`. */
function tn(string $key, $count, array $replace = []): string
{
    return I18n::choice($key, $count, $replace);
}

/** Locale-aware number for UI. */
function nfmt($value, int $decimals = 0): string
{
    return I18n::number($value, $decimals);
}

/** Escape text but keep line breaks (comments / plain bodies). UTF-8 emoji preserved. */
function e_nl(string $s): string {
    return nl2br(e($s), false);
}

/**
 * Normalize clipboard / statement amounts: "1 203 323,23", NBSP, thin spaces → "1203323.23".
 * Empty input → "".
 */
function money_normalize_input(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    $value = str_replace("\xc2\xa0", ' ', $value);
    $value = (string)preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}]/u', '', $value);
    $value = (string)preg_replace('/[\p{Z}\s]+/u', '', $value);
    return str_replace(',', '.', $value);
}

/** Parse money paste to float; invalid / empty → 0.0. */
function money_parse(string $value): float
{
    $normalized = money_normalize_input($value);
    if ($normalized === '' || !is_numeric($normalized)) {
        return 0.0;
    }
    return round((float)$normalized, 2);
}

/**
 * Signed amount HTML: green "+N" for direction>0, red "-N" for direction<0 (oper show_account_moves).
 */
function money_signed_html($amount, int $direction = 0, bool $withCurrency = true): string
{
    $n = round((float)$amount, 2);
    $formatted = class_exists('I18n', false) ? I18n::number(abs($n), 2) : number_format(abs($n), 2, '.', ' ');
    $plain = class_exists('I18n', false) ? I18n::number($n, 2) : number_format($n, 2, '.', ' ');
    $sym = '';
    if ($withCurrency && class_exists('I18n', false)) {
        $sym = ' ' . I18n::currencySymbol();
    }
    if ($direction > 0) {
        return '<strong class="money-signed money-in">+' . e($formatted) . e($sym) . '</strong>';
    }
    if ($direction < 0) {
        return '<strong class="money-signed money-out">−' . e($formatted) . e($sym) . '</strong>';
    }
    return '<strong class="money-signed">' . e($plain) . e($sym) . '</strong>';
}

/** Short label for long URLs (mobile-friendly). */
function short_url_label(string $url, int $max = 36): string {
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    $display = preg_replace('#^https?://#i', '', $url) ?? $url;
    $display = rtrim((string)$display, '/');
    if (mb_strlen($display, 'UTF-8') <= $max) {
        return $display;
    }
    return mb_substr($display, 0, $max - 1, 'UTF-8') . '…';
}

function linkify_text(string $text): string {
    $escaped = e($text);
    return (string)preg_replace_callback(
        '#(https?://[^\s<]+)#iu',
        static function (array $m): string {
            $url = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
            $url = rtrim($url, '.,);]');
            return '<a href="' . e($url) . '" rel="noopener noreferrer" target="_blank" class="url-short" title="' . e($url) . '">'
                . e(short_url_label($url)) . '</a>';
        },
        $escaped
    );
}

function linkify_html(string $html): string {
    $html = (string)preg_replace_callback(
        '#<a\s+([^>]*href=["\']([^"\']+)["\'][^>]*)>(.*?)</a>#is',
        static function (array $m): string {
            $href = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!html_safe_url($href, true)) {
                $inner = trim(strip_tags($m[3]));
                return e($inner !== '' ? $inner : $href);
            }
            $innerHtml = $m[3];
            // A nested tag means this regex may have stopped at an inner </a>.
            // Rewriting that slice would drop closing tags and break the surrounding page.
            if (preg_match('/<(?!\/?(?:b|strong|i|em|u|s|span|br|code)\b)[a-z]/i', $innerHtml)) {
                return $m[0];
            }
            $inner = trim(strip_tags($innerHtml));
            $external = html_link_is_external($href);
            $target = $external ? ' target="_blank"' : '';
            $rel = ' rel="nofollow ugc noopener"';
            // Keep media-only anchors (e.g. 2GIS rating badge <a><img></a>).
            if ($inner === '' && preg_match('#<(img|picture)\b#i', $innerHtml)) {
                return '<a href="' . e($href) . '"' . $rel . $target . '>' . $innerHtml . '</a>';
            }
            $label = short_url_label($inner !== '' ? $inner : $href);
            return '<a href="' . e($href) . '"' . $rel . $target . ' class="url-short" title="' . e($href) . '">'
                . e($label) . '</a>';
        },
        $html
    );
    $parts = preg_split('/(<[^>]+>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return $html;
    }
    $out = '';
    foreach ($parts as $part) {
        if ($part === '' || ($part[0] ?? '') === '<') {
            $out .= $part;
            continue;
        }
        $out .= (string)preg_replace_callback(
            '#(https?://[^\s<]+)#iu',
            static function (array $m): string {
                $url = rtrim($m[1], '.,);]');
                $external = html_link_is_external($url);
                $target = $external ? ' target="_blank"' : '';
                return '<a href="' . e($url) . '" rel="noopener noreferrer"' . $target . ' class="url-short" title="' . e($url) . '">'
                    . e(short_url_label($url)) . '</a>';
            },
            $part
        );
    }
    return $out;
}

/**
 * Soft HTML for news BIG / comments (legacy Pell HTML).
 * DOM allow-list: tags + per-tag attributes; strips on*, style, javascript:/data: URLs.
 */
function safe_html(string $html): string
{
    return linkify_html(html_sanitize($html));
}

/**
 * Narrow write-time reject: only event handlers inside tags (not prose like "JavaScript: …").
 * Authoritative filtering remains html_sanitize() on render.
 */
function html_ugc_reject_reason(string $html): ?string
{
    if ($html === '') {
        return null;
    }
    if (preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $html)) {
        return 'event_handler';
    }
    $decoded = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (preg_match('/<[^>]+href\s*=\s*["\']?\s*javascript\s*:/i', $decoded)) {
        return 'javascript_url';
    }
    return null;
}

/**
 * Validate img srcset candidates (url [descriptor], comma-separated).
 */
function html_safe_srcset(string $srcset): bool
{
    $srcset = trim(html_entity_decode($srcset, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($srcset === '' || strlen($srcset) > 2000) {
        return false;
    }
    foreach (explode(',', $srcset) as $part) {
        $part = trim($part);
        if ($part === '') {
            return false;
        }
        if (!preg_match('/^(\S+)(?:\s+(\d+w|\d+(\.\d+)?x))?$/u', $part, $m)) {
            return false;
        }
        if (!html_safe_url((string)$m[1], false, false)) {
            return false;
        }
    }

    return true;
}

/** True when href should open in a new tab (absolute http(s) to another host). */
function html_link_is_external(string $href): bool
{
    $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($href === '' || $href[0] === '#' || $href[0] === '/' || $href[0] === '?' || $href[0] === '.') {
        return false;
    }
    if (strpos($href, '//') === 0) {
        return true;
    }
    $scheme = strtolower((string)(parse_url($href, PHP_URL_SCHEME) ?? ''));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return false;
    }
    $host = strtolower((string)(parse_url($href, PHP_URL_HOST) ?? ''));
    if ($host === '') {
        return false;
    }
    $req = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    $reqHost = $req !== '' ? explode(':', $req)[0] : '';
    return $reqHost === '' || $host !== $reqHost;
}

/**
 * Allow http(s), mailto, tel, relative, #fragments; optional raster data:image (png/jpeg/gif/webp), max 48KiB.
 */
function html_safe_url(string $url, bool $allowMailtoTel = false, bool $allowDataImage = false): bool
{
    $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($url === '' || $url[0] === '#') {
        return true;
    }
    if (preg_match('#^\s*javascript\s*:#i', $url) || preg_match('#^\s*vbscript\s*:#i', $url)) {
        return false;
    }
    if (preg_match('#^\s*data\s*:#i', $url)) {
        // Raster only (no svg+xml — historical XSS surface). Soft cap for TEXT columns (~64KiB).
        $maxDataUri = 48 * 1024;
        if ($allowDataImage
            && strlen($url) <= $maxDataUri
            && preg_match('#^\s*data:image/(png|jpe?g|gif|webp);base64,[a-z0-9+/=\s]+$#i', $url)
        ) {
            return true;
        }
        return false;
    }
    // Protocol-relative
    if (strpos($url, '//') === 0) {
        return true;
    }
    // Relative path / query
    if ($url[0] === '/' || $url[0] === '?' || $url[0] === '.') {
        return true;
    }
    if (!preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*:#', $url)) {
        return true; // bare relative like "foo.jpg"
    }
    $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? ''));
    if ($scheme === 'http' || $scheme === 'https') {
        return true;
    }
    if ($allowMailtoTel && ($scheme === 'mailto' || $scheme === 'tel')) {
        return true;
    }
    return false;
}

/**
 * Staff-authored storefront articles in themes that opt in (theme.json "rich_html": true):
 * semantic/table tags plus class/id. Scripts, style, handlers and unsafe URLs are still stripped.
 *
 * @return array<string, list<string>>
 */
function html_sanitize_rich_allowlist(): array
{
    $block = [
        'class', 'id', 'role', 'aria-label', 'aria-hidden', 'aria-live',
        'aria-expanded', 'aria-controls', 'aria-current',
    ];
    $out = [];
    foreach ([
        'p', 'span', 'div', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code',
        'b', 'strong', 'i', 'em', 'small', 'mark', 'sup', 'sub', 'hr', 'br', 'u', 's', 'del',
        'section', 'article', 'header', 'footer', 'aside', 'nav', 'figure', 'figcaption',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'caption', 'dl', 'dt', 'dd',
        'details', 'summary',
    ] as $tag) {
        $out[$tag] = $block;
    }
    $out['details'] = array_merge($block, ['open']);
    $out['th'] = array_merge($block, ['colspan', 'rowspan', 'scope']);
    $out['td'] = array_merge($block, ['colspan', 'rowspan']);
    $out['ol'] = array_merge($block, ['start']);
    $out['a'] = array_merge($block, ['href', 'title', 'target', 'rel']);
    $out['img'] = array_merge($block, ['src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding']);
    // Plain buttons for theme JS hooks by class (no form submit, no data-* / handlers).
    $out['button'] = array_merge($block, ['type']);
    return $out;
}

/**
 * DOM-based HTML sanitizer (no Composer). On parse failure → escaped plain text.
 * $rich: wider allowlist for opted-in storefront themes (see html_sanitize_rich_allowlist).
 */
function html_sanitize(string $html, bool $rich = false): string
{
    $html = (string)$html;
    if (trim($html) === '') {
        return '';
    }
    if (!class_exists('DOMDocument')) {
        return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** @var array<string, list<string>> $allowed */
    $allowed = [
        'p' => [],
        'br' => [],
        'b' => [],
        'strong' => [],
        'i' => [],
        'em' => [],
        'u' => [],
        's' => [],
        'strike' => [],
        'del' => [],
        'ul' => [],
        'ol' => [],
        'li' => [],
        'a' => ['href', 'title', 'target', 'rel'],
        'span' => [],
        'div' => [],
        'h1' => [],
        'h2' => [],
        'h3' => [],
        'h4' => [],
        'blockquote' => [],
        'code' => [],
        'pre' => [],
        'hr' => [],
        'img' => ['src', 'alt', 'width', 'height'],
    ];
    if ($rich) {
        $allowed = array_merge($allowed, html_sanitize_rich_allowlist());
    }

    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $ok = false;
    try {
        $wrapped = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head>'
            . '<body><div id="fs-sanitize-root">' . $html . '</div></body></html>';
        $ok = @$doc->loadHTML($wrapped, LIBXML_NONET);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
    }
    if (!$ok) {
        return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    $root = $doc->getElementById('fs-sanitize-root');
    if (!$root instanceof DOMElement) {
        return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    $xpath = new DOMXPath($doc);
    $nodes = [];
    foreach ($xpath->query('.//*', $root) ?: [] as $el) {
        if ($el instanceof DOMElement) {
            $nodes[] = $el;
        }
    }
    for ($i = count($nodes) - 1; $i >= 0; $i--) {
        $el = $nodes[$i];
        if (!$el->parentNode) {
            continue;
        }
        $tag = strtolower($el->tagName);
        if (!isset($allowed[$tag])) {
            $parent = $el->parentNode;
            while ($el->firstChild) {
                $parent->insertBefore($el->firstChild, $el);
            }
            $parent->removeChild($el);
            continue;
        }
        html_sanitize_attrs($el, $allowed[$tag], $rich);
    }

    // Drop HTML comments under root
    foreach ($xpath->query('.//comment()', $root) ?: [] as $c) {
        if ($c->parentNode) {
            $c->parentNode->removeChild($c);
        }
    }

    // Strip literal <!-- / --> left in text after unwrapping <style> etc. (layout break)
    foreach ($xpath->query('.//text()', $root) ?: [] as $textNode) {
        if (!$textNode instanceof DOMText) {
            continue;
        }
        $t = (string)$textNode->nodeValue;
        if (strpos($t, '<!--') === false && strpos($t, '-->') === false) {
            continue;
        }
        $textNode->nodeValue = str_replace(['<!--', '-->'], '', $t);
    }

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $doc->saveHTML($child);
    }
    return $out;
}

/**
 * @param list<string> $allowedAttrs
 * @param bool $rich staff CMS mode: internal links keep normal rel (no nofollow/ugc)
 */
function html_sanitize_attrs(DOMElement $el, array $allowedAttrs, bool $rich = false): void
{
    if (!$el->hasAttributes()) {
        return;
    }
    $toRemove = [];
    foreach (iterator_to_array($el->attributes) as $attr) {
        if (!$attr instanceof DOMAttr) {
            continue;
        }
        $name = strtolower($attr->name);
        if (strpos($name, 'on') === 0
            || $name === 'style'
            || $name === 'srcdoc'
            || $name === 'formaction'
            || strpos($name, ':') !== false
        ) {
            $toRemove[] = $attr->name;
            continue;
        }
        if (!in_array($name, $allowedAttrs, true)) {
            $toRemove[] = $attr->name;
            continue;
        }
        $val = (string)$attr->value;
        if ($name === 'href' && !html_safe_url($val, true)) {
            $toRemove[] = $attr->name;
            continue;
        }
        if ($name === 'src') {
            $allowData = strtolower($el->tagName) === 'img';
            if (!html_safe_url($val, false, $allowData)) {
                $toRemove[] = $attr->name;
                continue;
            }
        }
        if ($name === 'srcset') {
            if (!html_safe_srcset($val)) {
                $toRemove[] = $attr->name;
                continue;
            }
        }
        if ($name === 'sizes' && !preg_match('/^[A-Za-z0-9\s.,:%()\-]{1,300}$/', $val)) {
            $toRemove[] = $attr->name;
            continue;
        }
        if ($name === 'open' && strtolower($el->tagName) === 'details') {
            // Boolean attribute; any value is fine, normalize later if needed.
        }
        if ($name === 'target') {
            $t = strtolower(trim($val));
            if ($t !== '_blank' && $t !== '_self') {
                $toRemove[] = $attr->name;
            }
        }
        if ($name === 'class' && !preg_match('/^[A-Za-z0-9 _-]{0,200}$/', $val)) {
            $toRemove[] = $attr->name;
        }
        if ($name === 'id' && !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $val)) {
            $toRemove[] = $attr->name;
        }
        if (($name === 'type' && strtolower($val) !== 'button')
            || ($name === 'aria-hidden' && !in_array(strtolower($val), ['true', 'false'], true))
            || ($name === 'aria-expanded' && !in_array(strtolower($val), ['true', 'false'], true))
            || ($name === 'aria-current' && !in_array(strtolower($val), ['true', 'false', 'page', 'step', 'location', 'date', 'time'], true))
            || ($name === 'aria-controls' && !preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $val))
            || ($name === 'aria-live' && !in_array(strtolower($val), ['polite', 'assertive', 'off'], true))
            || ($name === 'role' && !preg_match('/^[a-z]{2,20}$/', $val))
            || ($name === 'aria-label' && mb_strlen($val) > 200)
            || ($name === 'loading' && !in_array(strtolower($val), ['lazy', 'eager'], true))
            || ($name === 'decoding' && !in_array(strtolower($val), ['async', 'sync', 'auto'], true))
            || (in_array($name, ['colspan', 'rowspan', 'start'], true) && !preg_match('/^\d{1,3}$/', $val))
            || ($name === 'scope' && !in_array(strtolower($val), ['row', 'col', 'rowgroup', 'colgroup'], true))
        ) {
            $toRemove[] = $attr->name;
        }
    }
    foreach ($toRemove as $n) {
        $el->removeAttribute($n);
    }

    if (strtolower($el->tagName) === 'a' && $el->hasAttribute('href')) {
        $href = (string)$el->getAttribute('href');
        $external = html_link_is_external($href);
        if ($rich) {
            if ($external) {
                $el->setAttribute('rel', 'noopener noreferrer');
                $el->setAttribute('target', '_blank');
            } else {
                $el->removeAttribute('rel');
                $el->removeAttribute('target');
            }
            return;
        }
        $el->setAttribute('rel', 'nofollow ugc noopener');
        if ($external) {
            $el->setAttribute('target', '_blank');
        } else {
            $el->removeAttribute('target');
        }
    }
}

/** Request arrived over TLS (directly or via a trusted reverse proxy). */
function security_headers_is_https(): bool
{
    $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    if ($https !== '' && $https !== 'off' && $https !== '0') {
        return true;
    }
    if ((string)($_SERVER['SERVER_PORT'] ?? '') === '443') {
        return true;
    }
    // Proxy header counts only for a loopback peer (the proxy itself), never for remote clients.
    $peer = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    $local = $peer === '127.0.0.1' || $peer === '::1';
    if ($local && strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0])) === 'https') {
        return true;
    }
    return false;
}

/** Send hardening headers (CSP Report-Only first — many views still use inline handlers). */
function security_headers_send(): void
{
    if (headers_sent()) {
        return;
    }
    header(
        "Content-Security-Policy-Report-Only: default-src 'self'; img-src 'self' data: https:; "
        . "script-src 'self'; style-src 'self' 'unsafe-inline'; object-src 'none'; "
        . "base-uri 'self'; frame-ancestors 'self'"
    );
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
    // Only on TLS: browsers must never pin HSTS for a plain-http install (LAN, docker on :8080).
    if (security_headers_is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
    // Demo stands + admin front controller (index.php). Storefront site.php stays indexable.
    $noIndex = (class_exists('DemoMode', false) && DemoMode::readonly())
        || (class_exists('AppRuntime', false) && AppRuntime::isAdmin());
    if ($noIndex) {
        header('X-Robots-Tag: noindex, nofollow');
    }
}

/**
 * CMS article body: safe_html plus allowlisted review widgets (Yandex Maps / 2GIS).
 * Do not use for news or comments — those stay on safe_html.
 * $rich null = current storefront theme decides (theme.json "rich_html": true).
 */
function page_html(string $html, ?bool $rich = null): string {
    if ($rich === null) {
        $rich = class_exists('SiteTheme', false) && SiteTheme::richHtml();
    }
    $kept = [];
    $html = preg_replace_callback(
        '#<iframe\b([^>]*)>(.*?)</iframe>|<iframe\b([^>]*)/?>#is',
        static function (array $m) use (&$kept): string {
            $attrs = isset($m[1]) && $m[1] !== '' ? $m[1] : (string)($m[3] ?? '');
            $built = page_html_build_iframe($attrs);
            if ($built === null) {
                return '';
            }
            $i = count($kept);
            $kept[] = $built;
            return '{{PAGE_IFRAME_' . $i . '}}';
        },
        $html
    ) ?? $html;
    // Rich: authored markup as-is (no linkify rewrite of existing anchors / rel=nofollow).
    $out = $rich ? html_sanitize($html, true) : safe_html($html);
    foreach ($kept as $i => $iframe) {
        $out = str_replace('{{PAGE_IFRAME_' . $i . '}}', $iframe, $out);
    }
    return $out;
}

/** @return non-empty-string|null */
function page_html_build_iframe(string $attrBlob): ?string {
    if (!preg_match_all('/([a-zA-Z_:][-a-zA-Z0-9_:]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/', $attrBlob, $mm, PREG_SET_ORDER)) {
        return null;
    }
    $attrs = [];
    foreach ($mm as $row) {
        $name = strtolower($row[1]);
        if (preg_match('/=\s*"/', $row[0])) {
            $val = $row[2];
        } elseif (preg_match("/=\s*'/", $row[0])) {
            $val = $row[3];
        } else {
            $val = $row[4] ?? '';
        }
        $attrs[$name] = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $src = trim((string)($attrs['src'] ?? ''));
    if ($src === '' || !page_html_iframe_src_allowed($src)) {
        return null;
    }
    $allowedKeys = ['src', 'width', 'height', 'title', 'loading', 'style', 'frameborder', 'allowfullscreen', 'referrerpolicy'];
    $parts = [];
    foreach ($allowedKeys as $key) {
        if (!array_key_exists($key, $attrs)) {
            continue;
        }
        $val = trim((string)$attrs[$key]);
        if ($val === '') {
            continue;
        }
        if ($key === 'src') {
            $val = $src;
        }
        if ($key === 'allowfullscreen' && !preg_match('/^(1|true|allowfullscreen)$/i', $val)) {
            $val = 'true';
        }
        if ($key === 'style' && preg_match('/expression|javascript|url\s*\(\s*[\'"]?\s*javascript/i', $val)) {
            continue;
        }
        $parts[] = $key . '="' . htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
    }
    if ($parts === []) {
        return null;
    }
    return '<iframe ' . implode(' ', $parts) . '></iframe>';
}

function page_html_iframe_src_allowed(string $src): bool {
    if (preg_match('#^\s*javascript:#i', $src) || preg_match('#^\s*data:#i', $src)) {
        return false;
    }
    $p = parse_url($src);
    if (!is_array($p) || empty($p['scheme']) || empty($p['host'])) {
        return false;
    }
    $scheme = strtolower((string)$p['scheme']);
    if ($scheme !== 'https' && $scheme !== 'http') {
        return false;
    }
    $host = strtolower((string)$p['host']);
    $path = (string)($p['path'] ?? '');
    if (in_array($host, ['yandex.ru', 'www.yandex.ru', 'yandex.com', 'www.yandex.com'], true)
        && preg_match('#^/maps-reviews-widget/#', $path)) {
        return true;
    }
    if ($host === 'widget.2gis.ru') {
        return true;
    }
    return false;
}

/**
 * Comment body: keep simple HTML if present; otherwise escape + newlines + linkify.
 * Habit machine markers ([HABIT]…, [HABIT_SLOT|…]) are humanized when MyTasksHabits is loaded.
 */
function comment_html(string $text): string {
    if (class_exists('MyTasksHabits', false) && strpos($text, '[HABIT') !== false) {
        $text = MyTasksHabits::humanizeCommentText($text);
    }
    $plain = trim(strip_tags($text));
    $raw = trim($text);
    if ($raw === '' || $raw === $plain) {
        return nl2br(linkify_text($text), false);
    }
    return safe_html($text);
}

/** Normalize captured "new value" from legacy status brackets. */
function status_change_value(string $raw): string {
    $v = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $v = preg_replace('/\s+/u', ' ', $v) ?? $v;
    return trim($v);
}

/**
 * Split status-update comment into compact summary + body.
 * Legacy: "[ОЛ изменены с: … на X][Куратор…][Упр.контр.…] [Обоснование]:text"
 * New:    "ОЛ → X; Куратор → Y\ntext"
 *
 * @return array{summary:string,body:string}
 */
function status_comment_parts(string $text): array {
    $summary = [];
    $body = $text;

    // Obsolete managing-contract line — drop silently.
    $body = preg_replace('/\[Упр\.?\s*контр\.?[^\]]*\]/iu', '', $body) ?? $body;

    // Stored comment text stays in canonical Russian (operational parser); labels are translated for display.
    $rules = [
        ['re' => '/\[ОЛ изменены с:\s*.+?\s+на\s+(.+?)\]/isu', 'label' => 'helpers.meta.resp'],
        ['re' => '/\[Куратор заявки изменен с:\s*.+?\s+на\s+(.+?)\]/isu', 'label' => 'helpers.meta.curator'],
        ['re' => '/\[Статус изменен с\s*.+?\s+на\s+(.+?)\]/isu', 'label' => 'helpers.meta.status'],
        ['re' => '/\[Статус изменён на:\s*(.+?)\]/isu', 'label' => 'helpers.meta.status'],
        ['re' => '/\[Статус\s*→\s*(.+?)\]/isu', 'label' => 'helpers.meta.status'],
        ['re' => '/\[Дедлайн(?:\/ИНИТ)? изменен с\s*.+?\s+на\s+(.+?)\]/isu', 'label' => 'helpers.meta.deadline'],
        ['re' => '/\[Дедлайн\s*→\s*(.+?)\]/isu', 'label' => 'helpers.meta.deadline'],
    ];

    /** @var list<array{pos:int,len:int,label:string,value:string}> $hits */
    $hits = [];
    foreach ($rules as $rule) {
        if (!preg_match_all($rule['re'], $body, $mm, PREG_OFFSET_CAPTURE)) {
            continue;
        }
        foreach ($mm[0] as $i => $full) {
            $val = status_change_value((string)($mm[1][$i][0] ?? ''));
            if ($val === '') {
                continue;
            }
            $hits[] = [
                'pos' => (int)$full[1],
                'len' => strlen($full[0]),
                'label' => $rule['label'],
                'value' => $val,
            ];
        }
    }

    if ($hits) {
        usort($hits, static fn($a, $b) => $a['pos'] <=> $b['pos']);
        $ordered = $hits;
        for ($i = count($hits) - 1; $i >= 0; $i--) {
            $h = $hits[$i];
            $body = substr_replace($body, '', $h['pos'], $h['len']);
        }
        foreach ($ordered as $h) {
            $summary[] = t($h['label']) . ' → ' . $h['value'];
        }
    }

    // Drop leftover auto/system brackets we don't surface.
    $body = preg_replace(
        '/\[(?:Дедлайн\/ИНИТ автоматически|Статус автоматически|Изменения статусов блокированы)[^\]]*\]/iu',
        '',
        $body
    ) ?? $body;

    $body = preg_replace('/\s*\[Обоснование\]\s*:?\s*/iu', '', $body) ?? $body;
    $body = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $body) ?? trim($body);
    $body = preg_replace('/\n{3,}/u', "\n\n", $body) ?? $body;

    if (!$summary) {
        $lines = preg_split("/\r\n|\n|\r/", $body, 2) ?: [''];
        $first = trim((string)$lines[0]);
        if ($first !== '' && preg_match('/^(?:ОЛ|Куратор|Статус|ДЛ)\s*→/u', $first)) {
            $labelKeys = [
                'ОЛ' => 'helpers.meta.resp',
                'Куратор' => 'helpers.meta.curator',
                'Статус' => 'helpers.meta.status',
                'ДЛ' => 'helpers.meta.deadline',
            ];
            $segments = [];
            foreach (explode(';', $first) as $seg) {
                if (preg_match('/^\s*(ОЛ|Куратор|Статус|ДЛ)\s*→\s*(.*)$/su', $seg, $sm)) {
                    $val = trim($sm[2]);
                    if ($val === 'откл.') {
                        $val = t('helpers.meta.off');
                    }
                    $segments[] = t($labelKeys[$sm[1]]) . ' → ' . $val;
                } else {
                    $segments[] = trim($seg);
                }
            }
            return [
                'summary' => implode('; ', $segments),
                'body' => trim((string)($lines[1] ?? '')),
            ];
        }
    }

    return [
        'summary' => implode('; ', $summary),
        'body' => trim($body),
    ];
}

/** Deadline chip HTML for tickets. */
function deadline_chip(int $ts, bool $compact = false): string {
    if ($ts <= 0) {
        return '';
    }
    $date = $compact ? I18n::formatDate($ts, 'daymonth') : I18n::formatDate($ts, 'date');
    $label = t('helpers.deadline_chip', ['date' => $date]);
    $cls = 'deadline-chip';
    $end = mktime(23, 59, 59, (int)date('n', $ts), (int)date('j', $ts), (int)date('Y', $ts));
    if ($end < time()) {
        $cls .= ' is-overdue';
    } elseif ($end < time() + 2 * 86400) {
        $cls .= ' is-soon';
    }
    return '<span class="' . $cls . '" title="' . e(I18n::formatDate($ts, 'datetime')) . '">' . e($label) . '</span>';
}

/** Colored status pill from base_news_statuses row. */
function status_pill(?array $status, string $fallback = ''): string {
    if (!$status) {
        return $fallback !== '' ? '<span class="pill status-pill">' . e($fallback) . '</span>' : '';
    }
    $name = (string)($status['NAME'] ?? '');
    $color = trim((string)($status['COLOR'] ?? ''));
    if ($color === '' || strtolower($color) === 'white' || $color === '#fff' || $color === '#ffffff') {
        return '<span class="pill status-pill">' . e($name) . '</span>';
    }
    return '<span class="pill status-pill" style="background:' . e($color) . '33;color:' . e($color) . '">' . e($name) . '</span>';
}

/**
 * One-shot PRG flash (session). Type: ok|warn|error.
 */
function flash_set(string $type, string $message): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }
    $_SESSION['freesaas_flash'] = ['type' => $type, 'message' => $message];
}

/** @return array{type:string,message:string}|null */
function flash_take(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['freesaas_flash'])) {
        return null;
    }
    $flash = $_SESSION['freesaas_flash'];
    unset($_SESSION['freesaas_flash']);
    return is_array($flash) ? $flash : null;
}

function redirect(string $url): void {
    if (class_exists('NavContext', false)) {
        $url = NavContext::redirectUrl($url);
    }
    if (class_exists('EventBus', false)) {
        EventBus::emit('router.redirect', ['url' => $url]);
    }
    header('Location: ' . $url);
    exit;
}

function request_path(): string {
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH);
    $path = is_string($path) ? $path : '/';
    if ($path !== '/' && substr($path, -1) === '/') {
        $path = rtrim($path, '/');
    }
    return $path === '' ? '/' : $path;
}

/**
 * Cached php://input (readable once per request). Use before/instead of
 * file_get_contents('php://input') so CSRF and handlers share the same body.
 *
 * Tests may set $GLOBALS['FREESAAS_TEST_RAW_BODY'] (bypasses cache).
 */
function request_raw_body(): string
{
    // In-process dispatch (MCP / assistant / AgentHttp::capture) must not see the outer
    // JSON-RPC body: callers push the tool arguments here and restore the previous value.
    if (isset($GLOBALS['FREESAAS_RAW_BODY_OVERRIDE']) && is_string($GLOBALS['FREESAAS_RAW_BODY_OVERRIDE'])) {
        return $GLOBALS['FREESAAS_RAW_BODY_OVERRIDE'];
    }
    if (array_key_exists('FREESAAS_TEST_RAW_BODY', $GLOBALS)) {
        return (string)$GLOBALS['FREESAAS_TEST_RAW_BODY'];
    }
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $raw = file_get_contents('php://input');
    $cached = is_string($raw) ? $raw : '';

    return $cached;
}

function base_path(string $rel = ''): string {
    return dirname(__DIR__) . ($rel !== '' ? '/' . ltrim($rel, '/') : '');
}
