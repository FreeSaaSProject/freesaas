<?php
declare(strict_types=1);

/**
 * Outbound URL guards against SSRF (scheme, host, DNS → private/reserved IPs).
 * Pins resolved IP via CURLOPT_RESOLVE (anti DNS rebinding) and streams with a size cap.
 */
final class SafeHttp
{
    public const DEFAULT_MAX_BYTES = 10485760; // 10 MiB

    /**
     * Validate https URL for outbound fetch. Optionally allow http (never for user-controlled).
     *
     * `$allowPrivate` is the explicit escape hatch for on-premise targets that are
     * meant to be inside the LAN: a 1C server on 192.168.x.x, a model server on
     * 127.0.0.1. Scheme, userinfo, port and the metadata-host denylist are still
     * enforced, so this never turns into an arbitrary proxy — it only lifts the
     * "public IP required" rule, and only for call sites whose operator typed the
     * address on purpose. Do not pass it for URLs an untrusted party influences.
     *
     * @return array{ok:bool,error:string,host:string,ip:string,port:int}
     */
    public static function validateOutboundUrl(string $url, bool $httpsOnly = true, bool $allowPrivate = false): array
    {
        $url = trim($url);
        $fail = static function (string $error) use ($url): array {
            return ['ok' => false, 'error' => $error, 'host' => '', 'ip' => '', 'port' => 0];
        };
        if ($url === '' || strlen($url) > 2048) {
            return $fail('empty or too long url');
        }
        if (preg_match('#\s#', $url)) {
            return $fail('whitespace in url');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return $fail('unparseable url');
        }
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if ($httpsOnly) {
            if ($scheme !== 'https') {
                return $fail('https required');
            }
        } elseif ($scheme !== 'https' && $scheme !== 'http') {
            return $fail('http(s) required');
        }
        $host = strtolower((string)($parts['host'] ?? ''));
        if ($host === '') {
            return $fail('missing host');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return $fail('userinfo not allowed');
        }
        if (self::isBlockedHost($host) && !($allowPrivate && self::isPrivateLanHost($host))) {
            return $fail('blocked host');
        }
        $ip = self::resolvePublicIp($host, $allowPrivate);
        if ($ip === null) {
            return $fail('dns failed or private target');
        }
        $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'http' ? 80 : 443);
        if ($port < 1 || $port > 65535) {
            return $fail('invalid port');
        }
        return ['ok' => true, 'error' => '', 'host' => $host, 'ip' => $ip, 'port' => $port];
    }

    /**
     * SSRF guard for integration clients that keep their own curl handle (Bitrix/amoCRM/Clientics…).
     * Off unless `[app] outbound_guard_integrations=1` (legacy: operator-typed URL used as is, on-prem
     * LAN installs keep working). On: https only, public IP (or LAN with `[app] outbound_allow_private=1`),
     * DNS pinned to the validated IP, redirects off.
     *
     * @return array{ok:bool,error:string,opts:array<int,mixed>}
     */
    public static function guardIntegration(string $url): array
    {
        if ((string)Config::get('app', 'outbound_guard_integrations', '0') !== '1') {
            return ['ok' => true, 'error' => '', 'opts' => []];
        }
        $allowPrivate = (string)Config::get('app', 'outbound_allow_private', '0') === '1';
        $v = self::validateOutboundUrl($url, true, $allowPrivate);
        if (!$v['ok']) {
            return ['ok' => false, 'error' => 'outbound blocked: ' . $v['error'], 'opts' => []];
        }

        return [
            'ok' => true,
            'error' => '',
            'opts' => [
                CURLOPT_RESOLVE => [self::resolvePin($v['host'], (int)$v['port'], $v['ip'])],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ],
        ];
    }

    public static function isBlockedHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || $host === 'localhost' || $host === '0.0.0.0') {
            return true;
        }
        if (self::isLoopbackOrLinkLocalHost($host)) {
            return true;
        }
        // Literal IP in host
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return !self::isPublicIp($host);
        }
        // Metadata / cloud conveniences
        if ($host === 'metadata.google.internal' || substr($host, -15) === '.internal') {
            return true;
        }
        return false;
    }

    public static function isLoopbackOrLinkLocalHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || strpos($host, '127.') === 0;
    }

    public static function isPublicIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        // FILTER_FLAG_NO_PRIV_RANGE | NO_RES_RANGE blocks RFC1918, loopback, link-local, etc.
        return (bool)filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );
    }

    /**
     * True for the ranges an on-premise deployment legitimately talks to on its own LAN:
     * RFC1918, loopback and IPv6 ULA. Link-local, metadata and broadcast addresses stay denied,
     * so the escape hatch cannot reach a cloud metadata service.
     */
    public static function isPrivateLanIp(string $ip): bool
    {
        $ip = trim($ip, '[]');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        if (filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        )) {
            return false; // already public
        }
        if (strpos($ip, '169.254.') === 0 || strpos($ip, 'fe80:') === 0) {
            return false; // link-local: metadata endpoints live here
        }
        if (in_array($ip, ['0.0.0.0', '::', '255.255.255.255'], true)) {
            return false;
        }
        return true;
    }

    public static function isAllowedIp(string $ip, bool $allowPrivate = false): bool
    {
        return $allowPrivate ? self::isPrivateLanIp($ip) || self::isPublicIp($ip) : self::isPublicIp($ip);
    }

    /** Host part of the LAN hatch: loopback and literal private IPs, never metadata aliases. */
    public static function isPrivateLanHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || $host === '0.0.0.0') {
            return false;
        }
        if ($host === 'metadata.google.internal' || substr($host, -15) === '.internal') {
            return false;
        }
        if (self::isLoopbackOrLinkLocalHost($host)) {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isPrivateLanIp($host);
        }
        return false;
    }

    /** Resolve A/AAAA; every address must be public. Returns one public IP or null. */
    public static function resolvePublicIp(string $host, bool $allowPrivate = false): ?string
    {
        $host = strtolower(trim($host, '[]'));
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return self::isAllowedIp($host, $allowPrivate) ? $host : null;
        }
        $records = @dns_get_record($host, DNS_A + DNS_AAAA);
        if (!is_array($records) || $records === []) {
            // Fallback gethostbynamel (A only)
            $ips = @gethostbynamel($host);
            if (!is_array($ips) || $ips === []) {
                return null;
            }
            foreach ($ips as $ip) {
                if (!self::isAllowedIp((string)$ip, $allowPrivate)) {
                    return null;
                }
            }
            return (string)$ips[0];
        }
        $first = null;
        foreach ($records as $rec) {
            $ip = (string)($rec['ip'] ?? $rec['ipv6'] ?? '');
            if ($ip === '') {
                continue;
            }
            if (!self::isAllowedIp($ip, $allowPrivate)) {
                return null;
            }
            if ($first === null) {
                $first = $ip;
            }
        }
        return $first;
    }

    /**
     * GET body with streaming size cap; no open redirects to private IPs; DNS pin via CURLOPT_RESOLVE.
     *
     * Pass `$allowPrivate = true` only for operator-supplied on-premise targets (LAN 1C, local LLM).
     *
     * @return array{ok:bool,body:string,http:int,error:string,final_url:string}
     */
    public static function get(
        string $url,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $timeout = 10,
        int $maxRedirects = 3,
        array $headers = [],
        bool $allowPrivate = false,
        bool $httpsOnly = true
    ): array {
        $empty = ['ok' => false, 'body' => '', 'http' => 0, 'error' => '', 'final_url' => $url];
        $current = $url;
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $v = self::validateOutboundUrl($current, $httpsOnly, $allowPrivate);
            if (!$v['ok']) {
                $empty['error'] = $v['error'];
                $empty['final_url'] = $current;
                return $empty;
            }
            if (!function_exists('curl_init')) {
                $empty['error'] = 'curl required';
                return $empty;
            }
            $ch = curl_init($current);
            if ($ch === false) {
                $empty['error'] = 'curl_init failed';
                return $empty;
            }
            $hdr = $headers;
            if ($hdr === []) {
                $hdr = ['Accept: */*', 'User-Agent: FreeSaaS-SafeHttp/1.0'];
            }
            $headerBlob = '';
            $body = '';
            $tooLarge = false;
            $headerDone = false;
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_PROTOCOLS => $httpsOnly ? CURLPROTO_HTTPS : (CURLPROTO_HTTPS | CURLPROTO_HTTP),
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => $hdr,
                CURLOPT_HEADER => false,
                CURLOPT_RESOLVE => [self::resolvePin($v['host'], (int)$v['port'], $v['ip'])],
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headerBlob, &$headerDone, $maxBytes, &$tooLarge): int {
                    $headerBlob .= $line;
                    if ($line === "\r\n" || $line === "\n") {
                        $headerDone = true;
                        $cl = self::headerValue($headerBlob, 'Content-Length');
                        if ($cl !== '' && ctype_digit($cl) && (int)$cl > $maxBytes) {
                            $tooLarge = true;
                            return 0;
                        }
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$body, $maxBytes, &$tooLarge): int {
                    if ($tooLarge) {
                        return 0;
                    }
                    $body .= $chunk;
                    if (strlen($body) > $maxBytes) {
                        $body = substr($body, 0, $maxBytes);
                        $tooLarge = true;
                        return 0;
                    }
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($tooLarge) {
                $empty['error'] = 'response too large';
                $empty['http'] = $code;
                $empty['final_url'] = $current;
                return $empty;
            }
            // Write/header abort yields CURLE_WRITE_ERROR (23) — already handled via tooLarge.
            if ($ok === false || ($errno !== 0 && $errno !== 23)) {
                $empty['error'] = $err !== '' ? $err : 'curl failed';
                $empty['http'] = $code;
                $empty['final_url'] = $current;
                return $empty;
            }
            if ($code >= 300 && $code < 400) {
                $loc = self::headerValue($headerBlob, 'Location');
                if ($loc === '' || $hop >= $maxRedirects) {
                    $empty['error'] = 'redirect refused';
                    $empty['http'] = $code;
                    $empty['final_url'] = $current;
                    return $empty;
                }
                $current = self::resolveRedirect($current, $loc);
                continue;
            }
            if ($code < 200 || $code >= 300) {
                $empty['error'] = 'http ' . $code;
                $empty['http'] = $code;
                $empty['final_url'] = $current;
                return $empty;
            }
            return [
                'ok' => true,
                'body' => $body,
                'http' => $code,
                'error' => '',
                'final_url' => $current,
            ];
        }
        $empty['error'] = 'too many redirects';
        $empty['final_url'] = $current;
        return $empty;
    }

    /**
     * POST with the same rules as get(): https, public address, pinned DNS, size cap; redirects are never followed.
     * The body comes back for any HTTP code, ok = 2xx.
     *
     * Pass `$allowPrivate = true` only for operator-supplied on-premise targets (LAN 1C), same hatch as get().
     *
     * @param list<string> $headers
     * @return array{ok:bool,body:string,http:int,error:string} http 0 = the answer did not arrive
     */
    public static function post(string $url, string $body, array $headers = [], int $maxBytes = self::DEFAULT_MAX_BYTES, int $timeout = 30, bool $allowPrivate = false): array
    {
        return self::send('POST', $url, $body, $headers, $maxBytes, $timeout, $allowPrivate);
    }

    /**
     * PUT / PATCH / DELETE / POST with the same SSRF rules as get(). Redirects are never followed.
     *
     * @param list<string> $headers
     * @return array{ok:bool,body:string,http:int,error:string}
     */
    public static function send(
        string $method,
        string $url,
        string $body = '',
        array $headers = [],
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $timeout = 30,
        bool $allowPrivate = false,
        bool $httpsOnly = true
    ): array {
        $method = strtoupper(trim($method));
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return ['ok' => false, 'body' => '', 'http' => 0, 'error' => 'bad method'];
        }
        $v = self::validateOutboundUrl($url, $httpsOnly, $allowPrivate);
        if (!$v['ok']) {
            return ['ok' => false, 'body' => '', 'http' => 0, 'error' => $v['error']];
        }
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'body' => '', 'http' => 0, 'error' => 'curl required'];
        }
        $out = '';
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
            CURLOPT_PROTOCOLS => $httpsOnly ? CURLPROTO_HTTPS : (CURLPROTO_HTTPS | CURLPROTO_HTTP),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING => '',
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RESOLVE => [self::resolvePin($v['host'], (int)$v['port'], $v['ip'])],
            CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$out, $maxBytes): int {
                $out .= $chunk;

                return strlen($out) > $maxBytes ? 0 : strlen($chunk);
            },
        ];
        if ($method !== 'GET' && $method !== 'DELETE') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        } elseif ($method === 'DELETE' && $body !== '') {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($ok === false) {
            return ['ok' => false, 'body' => '', 'http' => 0, 'error' => strlen($out) > $maxBytes ? 'response too large' : (curl_error($ch) ?: 'curl failed')];
        }

        return ['ok' => $http >= 200 && $http < 300, 'body' => $out, 'http' => $http, 'error' => $http >= 200 && $http < 300 ? '' : 'http ' . $http];
    }

    /**
     * Download to file with streaming size cap and SSRF checks (redirects re-validated).
     *
     * @return array{ok:bool,path:string,bytes:int,error:string,final_url:string}
     */
    public static function downloadToFile(
        string $url,
        string $destPath,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        int $timeout = 120,
        int $maxRedirects = 3
    ): array {
        $fail = static function (string $error, string $finalUrl) : array {
            return [
                'ok' => false,
                'path' => '',
                'bytes' => 0,
                'error' => $error,
                'final_url' => $finalUrl,
            ];
        };
        $current = $url;
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $v = self::validateOutboundUrl($current, true);
            if (!$v['ok']) {
                return $fail($v['error'], $current);
            }
            if (!function_exists('curl_init')) {
                return $fail('curl required', $current);
            }
            $dir = dirname($destPath);
            if (!is_dir($dir)) {
                @mkdir($dir, 0755, true);
            }
            $fp = @fopen($destPath, 'wb');
            if ($fp === false) {
                return $fail('write failed', $current);
            }
            $headerBlob = '';
            $bytes = 0;
            $tooLarge = false;
            $ch = curl_init($current);
            if ($ch === false) {
                fclose($fp);
                @unlink($destPath);
                return $fail('curl_init failed', $current);
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => ['Accept: */*', 'User-Agent: FreeSaaS-SafeHttp/1.0'],
                CURLOPT_HEADER => false,
                CURLOPT_RESOLVE => [self::resolvePin($v['host'], (int)$v['port'], $v['ip'])],
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headerBlob, $maxBytes, &$tooLarge): int {
                    $headerBlob .= $line;
                    if ($line === "\r\n" || $line === "\n") {
                        $cl = self::headerValue($headerBlob, 'Content-Length');
                        if ($cl !== '' && ctype_digit($cl) && (int)$cl > $maxBytes) {
                            $tooLarge = true;
                            return 0;
                        }
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use ($fp, &$bytes, $maxBytes, &$tooLarge): int {
                    if ($tooLarge) {
                        return 0;
                    }
                    $len = strlen($chunk);
                    if ($bytes + $len > $maxBytes) {
                        $tooLarge = true;
                        return 0;
                    }
                    $w = fwrite($fp, $chunk);
                    if ($w === false) {
                        return 0;
                    }
                    $bytes += $w;
                    return $len;
                },
            ]);
            $ok = curl_exec($ch);
            $errno = curl_errno($ch);
            $err = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            fclose($fp);
            if ($tooLarge) {
                @unlink($destPath);
                return $fail('response too large', $current);
            }
            if ($ok === false || ($errno !== 0 && $errno !== 23)) {
                @unlink($destPath);
                return $fail($err !== '' ? $err : 'curl failed', $current);
            }
            if ($code >= 300 && $code < 400) {
                @unlink($destPath);
                $loc = self::headerValue($headerBlob, 'Location');
                if ($loc === '' || $hop >= $maxRedirects) {
                    return $fail('redirect refused', $current);
                }
                $current = self::resolveRedirect($current, $loc);
                continue;
            }
            if ($code < 200 || $code >= 300) {
                @unlink($destPath);
                return $fail('http ' . $code, $current);
            }
            return [
                'ok' => true,
                'path' => $destPath,
                'bytes' => $bytes,
                'error' => '',
                'final_url' => $current,
            ];
        }
        return $fail('too many redirects', $current);
    }

    /** CURLOPT_RESOLVE entry: host:port:ip (IPv6 bracketed). */
    private static function resolvePin(string $host, int $port, string $ip): string
    {
        $host = trim($host, '[]');
        $ip = trim($ip, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $ip = '[' . $ip . ']';
        }
        return $host . ':' . $port . ':' . $ip;
    }

    private static function headerValue(string $headers, string $name): string
    {
        if (preg_match('/(?:^|\r\n)' . preg_quote($name, '/') . ':\s*(.+?)(?:\r\n|$)/i', $headers, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    private static function resolveRedirect(string $base, string $location): string
    {
        $location = trim($location);
        if ($location === '') {
            return $base;
        }
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $bp = parse_url($base);
        if (!is_array($bp) || empty($bp['scheme']) || empty($bp['host'])) {
            return $location;
        }
        $origin = $bp['scheme'] . '://' . $bp['host']
            . (isset($bp['port']) ? ':' . $bp['port'] : '');
        if (isset($location[0]) && $location[0] === '/') {
            return $origin . $location;
        }
        $path = (string)($bp['path'] ?? '/');
        $dir = preg_replace('#/[^/]*$#', '/', $path) ?: '/';
        return $origin . $dir . $location;
    }
}
