<?php
declare(strict_types=1);

/** OAuth2 authorization-code (+ PKCE) helpers for MCP / GPT Actions. */
final class OAuthServer
{
    public const SCOPE_READ = 'ops.read';
    public const SCOPE_WRITE = 'ops.write';

    public static function hashSecret(string $plain): string
    {
        return hash('sha256', $plain);
    }

    public static function verifySecret(string $plain, string $hash): bool
    {
        if ($plain === '' || $hash === '') {
            return false;
        }
        return hash_equals($hash, self::hashSecret($plain));
    }

    public static function normalizeScopes(string $scopes): string
    {
        $parts = preg_split('/\s+/', trim($scopes)) ?: [];
        $allowed = [self::SCOPE_READ => true, self::SCOPE_WRITE => true];
        $out = [];
        foreach ($parts as $p) {
            $p = strtolower(trim($p));
            if ($p !== '' && isset($allowed[$p]) && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        if ($out === []) {
            $out[] = self::SCOPE_READ;
        }
        // write implies read
        if (in_array(self::SCOPE_WRITE, $out, true) && !in_array(self::SCOPE_READ, $out, true)) {
            array_unshift($out, self::SCOPE_READ);
        }
        return implode(' ', $out);
    }

    /** @return list<string> */
    public static function parseScopes(string $scopes): array
    {
        $norm = self::normalizeScopes($scopes);
        return $norm === '' ? [] : explode(' ', $norm);
    }

    public static function hasScope(string $granted, string $need): bool
    {
        return in_array($need, self::parseScopes($granted), true);
    }

    /**
     * Intersect requested scopes with client-allowed scopes.
     */
    public static function intersectScopes(string $requested, string $allowed): string
    {
        $req = self::parseScopes($requested !== '' ? $requested : $allowed);
        $allow = array_flip(self::parseScopes($allowed));
        $out = [];
        foreach ($req as $s) {
            if (isset($allow[$s])) {
                $out[] = $s;
            }
        }
        if ($out === []) {
            $out[] = self::SCOPE_READ;
            if (!isset($allow[self::SCOPE_READ])) {
                // client has no read — fall back to whatever client allows
                $out = self::parseScopes($allowed);
            }
        }
        return implode(' ', $out);
    }

    public static function publicBaseUrl(): string
    {
        // Same origin as ASR/webhooks: Settings → Public URL (app.base_url). Not app.public_host (storefront).
        $configured = rtrim(trim((string)Config::get('app', 'base_url', '')), '/');
        if ($configured !== '') {
            return $configured;
        }
        // Legacy one-off key (prefer migrating to app.base_url via /settings).
        $legacy = rtrim(trim((string)Config::get('llm', 'public_base', '')), '/');
        if ($legacy !== '') {
            return $legacy;
        }
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443)
            || (strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https');
        $host = trim((string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost'));
        if ($host === '') {
            $host = 'localhost';
        }
        return ($https ? 'https' : 'http') . '://' . $host;
    }

    public static function authorizeUrl(): string
    {
        return self::publicBaseUrl() . '/oauth/authorize';
    }

    public static function tokenUrl(): string
    {
        return self::publicBaseUrl() . '/oauth/token';
    }

    public static function revokeUrl(): string
    {
        return self::publicBaseUrl() . '/oauth/revoke';
    }

    public static function mcpUrl(): string
    {
        return self::publicBaseUrl() . '/llm/mcp';
    }

    public static function openapiUrl(): string
    {
        return self::publicBaseUrl() . '/llm/openapi.json';
    }

    /** DCR registrations allowed per client IP inside DCR_WINDOW (anonymous endpoint). */
    public const DCR_MAX_PER_IP = 10;
    public const DCR_WINDOW = 3600;

    /**
     * Anonymous /oauth/register budget: per-IP file bucket. Records the attempt when allowed.
     */
    public static function dcrRateAllow(string $ip, ?int $now = null): bool
    {
        $now = $now ?? time();
        $dir = base_path('var/auth_throttle');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $path = $dir . '/dcr-' . hash('sha256', $ip) . '.json';
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $first = is_array($data) ? (int)($data['first'] ?? 0) : 0;
        $count = is_array($data) ? (int)($data['count'] ?? 0) : 0;
        if ($first < 1 || $now - $first > self::DCR_WINDOW) {
            $first = $now;
            $count = 0;
        }
        if ($count >= self::DCR_MAX_PER_IP) {
            return false;
        }
        @file_put_contents($path, json_encode(['first' => $first, 'count' => $count + 1]), LOCK_EX);

        return true;
    }

    public static function dcrClearRate(string $ip): void
    {
        $path = base_path('var/auth_throttle') . '/dcr-' . hash('sha256', $ip) . '.json';
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** `[llm] oauth_dcr_enabled=0` turns anonymous registration off (CIMD / pre-registered clients stay). */
    public static function dcrEnabled(): bool
    {
        return (string)Config::get('llm', 'oauth_dcr_enabled', '1') !== '0';
    }

    /** Total cap of dynamically registered clients (`[llm] oauth_dcr_max`, default 500). */
    public static function dcrMaxClients(): int
    {
        return max(1, (int)Config::get('llm', 'oauth_dcr_max', '500'));
    }

    public static function registerUrl(): string
    {
        return self::publicBaseUrl() . '/oauth/register';
    }

    /**
     * Public vendor hosts for CIMD *fetch* (never loopback / private — SSRF).
     * Loopback is allowed only as redirect_uri for native apps (RFC 8252).
     * github.com is intentionally absent: Copilot documents are pinned by exact URL.
     *
     * @return list<string>
     */
    public static function trustedCimdHosts(): array
    {
        return [
            'chatgpt.com',
            'openai.com',
            'oaistatic.com',
            'claude.ai',
            'claude.com',
            'anthropic.com',
            'grok.com',
            'x.ai',
            'antigravity.google',
            'cursor.com',
            'vscode.dev',
            'zed.dev',
            'goose-docs.ai',
            'opencode.ai',
            'kiro.dev',
            'pi.dev',
            'nousresearch.github.io',
        ];
    }

    /**
     * Public vendor hosts for CIMD *fetch* (never loopback / private — SSRF).
     * Loopback is allowed only as redirect_uri for native apps (RFC 8252).
     */
    public static function isTrustedOAuthHost(string $host): bool
    {
        $host = strtolower(trim($host, '[]'));
        if ($host === '' || SafeHttp::isLoopbackOrLinkLocalHost($host) || SafeHttp::isBlockedHost($host)) {
            return false;
        }
        foreach (self::trustedCimdHosts() as $suf) {
            if ($host === $suf || substr($host, -strlen('.' . $suf)) === '.' . $suf) {
                return true;
            }
        }
        return false;
    }

    /**
     * Hosts accepted only as https redirect_uri (DCR / CIMD metadata), never as CIMD fetch targets.
     * Alice (Yandex) MCP clients register `https://alice.yandex.ru/plugins/oauth/callback`.
     * Antigravity Remote Agents register `https://antigravity.google.com/oauth/callback`.
     *
     * @return list<string>
     */
    public static function trustedRedirectOnlyHosts(): array
    {
        return ['alice.yandex.ru', 'antigravity.google.com'];
    }

    /**
     * Exact native-app callbacks. Custom schemes are never fetched and are not host-wide.
     *
     * @return list<string>
     */
    public static function trustedNativeRedirectUris(): array
    {
        return [
            'cursor://anysphere.cursor-mcp/oauth/callback',
            'github-app://oauth/callback',
        ];
    }

    public static function isTrustedRedirectUri(string $uri): bool
    {
        $uri = trim($uri);
        if ($uri === '') {
            return false;
        }
        foreach (self::trustedNativeRedirectUris() as $native) {
            if (hash_equals($native, $uri)) {
                return true;
            }
        }
        if (!preg_match('#^https?://#i', $uri)) {
            return false;
        }
        $host = parse_url($uri, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return false;
        }
        // Native Codex/ChatGPT apps: loopback redirect only (not a fetch target).
        if (self::isLoopbackHost($host)) {
            return true;
        }
        if (self::isTrustedOAuthHost($host)) {
            return true;
        }
        $host = strtolower($host);
        $scheme = strtolower((string)parse_url($uri, PHP_URL_SCHEME));
        return $scheme === 'https' && in_array($host, self::trustedRedirectOnlyHosts(), true);
    }

    public static function isLoopbackHost(string $host): bool
    {
        $host = strtolower(trim($host));
        return $host === 'localhost' || $host === '127.0.0.1' || $host === '[::1]' || $host === '::1';
    }

    /**
     * Exact match, or RFC 8252 loopback: any port on 127.0.0.1 / localhost.
     *
     * @param list<string> $registered
     */
    public static function redirectUriAllowed(string $requested, array $registered): bool
    {
        $requested = trim($requested);
        if ($requested === '') {
            return false;
        }
        foreach ($registered as $reg) {
            $reg = trim((string)$reg);
            if ($reg !== '' && hash_equals($reg, $requested)) {
                return true;
            }
        }
        $reqParts = parse_url($requested);
        if (!is_array($reqParts)) {
            return false;
        }
        $reqHost = strtolower((string)($reqParts['host'] ?? ''));
        if (!self::isLoopbackHost($reqHost)) {
            return false;
        }
        $reqScheme = strtolower((string)($reqParts['scheme'] ?? 'http'));
        $reqPath = (string)($reqParts['path'] ?? '');
        $reqQuery = (string)($reqParts['query'] ?? '');
        foreach ($registered as $reg) {
            $regParts = parse_url(trim((string)$reg));
            if (!is_array($regParts)) {
                continue;
            }
            $regHost = strtolower((string)($regParts['host'] ?? ''));
            if (!self::isLoopbackHost($regHost)) {
                continue;
            }
            // localhost ↔ 127.0.0.1 treated as same for native Codex/ChatGPT apps
            $regScheme = strtolower((string)($regParts['scheme'] ?? 'http'));
            $regPath = (string)($regParts['path'] ?? '');
            $regQuery = (string)($regParts['query'] ?? '');
            if ($regScheme === $reqScheme && $regPath === $reqPath && $regQuery === $reqQuery) {
                return true;
            }
        }
        return false;
    }

    /**
     * Built-in CIMD docs when the host cannot fetch chatgpt.com (common on shared hosting).
     *
     * @return array<string,array<string,mixed>>
     */
    public static function knownCimdDocuments(): array
    {
        return [
            'https://chatgpt.com/oauth/client.json' => [
                'client_id' => 'https://chatgpt.com/oauth/client.json',
                'client_name' => 'ChatGPT',
                'redirect_uris' => [
                    'https://chatgpt.com/connector_platform_oauth_redirect',
                    'https://chat.openai.com/connector_platform_oauth_redirect',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://chatgpt.com/oauth/codex/client.json' => [
                'client_id' => 'https://chatgpt.com/oauth/codex/client.json',
                'client_name' => 'Codex',
                'application_type' => 'native',
                'redirect_uris' => [
                    'http://127.0.0.1/callback',
                    'http://localhost/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            // Claude.ai hosted connectors (CIMD). Datacenter fetch often 403 — keep pinned.
            // @see https://claude.com/docs/connectors/building/authentication
            'https://claude.ai/oauth/mcp-oauth-client-metadata' => [
                'client_id' => 'https://claude.ai/oauth/mcp-oauth-client-metadata',
                'client_name' => 'Claude',
                'client_uri' => 'https://claude.ai',
                'redirect_uris' => [
                    'https://claude.ai/api/mcp/auth_callback',
                    'https://claude.com/api/mcp/auth_callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            // Claude Code (native loopback) — same port-agnostic match as Codex.
            'https://claude.ai/oauth/claude-code-oauth-client-metadata' => [
                'client_id' => 'https://claude.ai/oauth/claude-code-oauth-client-metadata',
                'client_name' => 'Claude Code',
                'application_type' => 'native',
                'redirect_uris' => [
                    'http://127.0.0.1/callback',
                    'http://localhost/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            // @see https://antigravity.google/docs/build-mcp-servers/
            'https://antigravity.google/oauth/client-metadata.json' => [
                'client_id' => 'https://antigravity.google/oauth/client-metadata.json',
                'client_name' => 'Google Antigravity',
                'client_uri' => 'https://antigravity.google',
                'redirect_uris' => [
                    'https://antigravity.google/oauth-callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://cursor.com/oauth/mcp-client.json' => [
                'client_id' => 'https://cursor.com/oauth/mcp-client.json',
                'client_name' => 'Cursor',
                'client_uri' => 'https://cursor.com',
                'redirect_uris' => [
                    'https://www.cursor.com/agents/mcp/oauth/callback',
                    'https://www.cursor.com/bot/mcp/oauth/callback',
                    'https://grok.com/connectors-oauth-exchange-code/',
                    'http://localhost:8787/callback',
                    'http://127.0.0.1:8787/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://vscode.dev/oauth/client-metadata.json' => [
                'client_id' => 'https://vscode.dev/oauth/client-metadata.json',
                'client_name' => 'Visual Studio Code',
                'application_type' => 'native',
                'redirect_uris' => [
                    'http://127.0.0.1:33418/',
                    'https://vscode.dev/redirect',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://zed.dev/oauth/client-metadata.json' => [
                'client_id' => 'https://zed.dev/oauth/client-metadata.json',
                'client_name' => 'Zed',
                'application_type' => 'native',
                'redirect_uris' => [
                    'http://127.0.0.1/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://goose-docs.ai/oauth/client-metadata.json' => [
                'client_id' => 'https://goose-docs.ai/oauth/client-metadata.json',
                'client_name' => 'goose',
                'redirect_uris' => [
                    'http://127.0.0.1/oauth_callback',
                    'http://[::1]/oauth_callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://opencode.ai/oauth/opencode/client.json' => [
                'client_id' => 'https://opencode.ai/oauth/opencode/client.json',
                'client_name' => 'opencode',
                'application_type' => 'native',
                'redirect_uris' => [
                    'http://127.0.0.1/callback',
                    'http://localhost/callback',
                    'http://127.0.0.1/mcp/oauth/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://kiro.dev/oauth/client-metadata.json' => [
                'client_id' => 'https://kiro.dev/oauth/client-metadata.json',
                'client_name' => 'Kiro',
                'redirect_uris' => [
                    'http://localhost/oauth/callback',
                    'http://127.0.0.1/oauth/callback',
                    'http://localhost/kiro-mcp/oauth/callback',
                    'http://127.0.0.1/kiro-mcp/oauth/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://pi.dev/oauth/client.json' => [
                'client_id' => 'https://pi.dev/oauth/client.json',
                'client_name' => 'pi',
                'application_type' => 'native',
                'redirect_uris' => [
                    'http://127.0.0.1/callback',
                    'http://localhost/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://nousresearch.github.io/hermes-agent/docs/oauth/client-metadata.json' => [
                'client_id' => 'https://nousresearch.github.io/hermes-agent/docs/oauth/client-metadata.json',
                'client_name' => 'Hermes Agent',
                'application_type' => 'native',
                'redirect_uris' => [
                    'http://127.0.0.1:27890/callback',
                    'http://localhost:27890/callback',
                    'http://127.0.0.1:27891/callback',
                    'http://localhost:27891/callback',
                    'http://127.0.0.1:27892/callback',
                    'http://localhost:27892/callback',
                    'http://127.0.0.1:27893/callback',
                    'http://localhost:27893/callback',
                    'http://127.0.0.1:27894/callback',
                    'http://localhost:27894/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            // github.com hosts user content, so these two documents are pinned by exact URL.
            'https://github.com/copilot/desktop/client-metadata.json' => [
                'client_id' => 'https://github.com/copilot/desktop/client-metadata.json',
                'client_name' => 'GitHub Copilot',
                'application_type' => 'native',
                'redirect_uris' => [
                    'github-app://oauth/callback',
                    'http://127.0.0.1/',
                    'http://127.0.0.1/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
            'https://github.com/copilot/cli/client-metadata.json' => [
                'client_id' => 'https://github.com/copilot/cli/client-metadata.json',
                'client_name' => 'GitHub Copilot CLI',
                'application_type' => 'native',
                'redirect_uris' => [
                    'http://127.0.0.1/',
                    'http://127.0.0.1/callback',
                ],
                'token_endpoint_auth_method' => 'none',
            ],
        ];
    }

    public static function isPinnedCimdUrl(string $url): bool
    {
        return isset(self::knownCimdDocuments()[trim($url)]);
    }

    /**
     * Resolve pre-registered, DCR, or CIMD (HTTPS client_id URL) client.
     *
     * @return array<string,mixed>|null hydrated client row
     */
    public static function resolveClient(string $clientId): ?array
    {
        $clientId = trim($clientId);
        if ($clientId === '') {
            return null;
        }
        // A card of another FreeSaaS is read by the consent page only (McpPeer::client), never for an anonymous request.
        if (McpPeer::isCard($clientId)) {
            return OAuthClientsRepository::findByClientId($clientId);
        }
        // Always refresh CIMD from document / fallback (redirect allowlists evolve).
        if (preg_match('#^https://#i', $clientId)) {
            $cimd = self::resolveCimdClient($clientId);
            if ($cimd !== null) {
                return $cimd;
            }
        }
        $row = OAuthClientsRepository::findByClientId($clientId);
        if ($row !== null) {
            return $row;
        }
        return null;
    }

    /**
     * Fetch Client ID Metadata Document and upsert a local stub client.
     *
     * @return array<string,mixed>|null
     */
    public static function resolveCimdClient(string $clientIdUrl): ?array
    {
        $clientIdUrl = trim($clientIdUrl);
        $host = parse_url($clientIdUrl, PHP_URL_HOST);
        $pinned = self::isPinnedCimdUrl($clientIdUrl);
        if (!$pinned && (!is_string($host) || !self::isTrustedOAuthHost($host))) {
            return null;
        }
        // Prefer pinned docs for known vendors (cloud egress often gets 403 from Claude/OpenAI CDN).
        $known = self::knownCimdDocuments();
        $meta = $known[$clientIdUrl] ?? null;
        if ($meta === null) {
            $meta = self::httpGetJson($clientIdUrl);
        }
        if (!is_array($meta)) {
            return null;
        }
        $uris = [];
        if (isset($meta['redirect_uris']) && is_array($meta['redirect_uris'])) {
            foreach ($meta['redirect_uris'] as $u) {
                $u = trim((string)$u);
                if ($u !== '' && self::isTrustedRedirectUri($u)) {
                    $uris[] = $u;
                }
            }
        }
        $uris = array_values(array_unique($uris));
        if ($uris === []) {
            return null;
        }
        $name = trim((string)($meta['client_name'] ?? 'CIMD client'));
        if ($name === '') {
            $name = 'CIMD client';
        }
        $upsert = OAuthClientsRepository::upsertExternal(
            $clientIdUrl,
            $name,
            $uris,
            self::SCOPE_READ . ' ' . self::SCOPE_WRITE,
            true // public client (auth method none / PKCE)
        );
        return $upsert['ok'] ? OAuthClientsRepository::findByClientId($clientIdUrl) : null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function httpGetJson(string $url): ?array
    {
        $url = trim($url);
        $pinned = self::isPinnedCimdUrl($url);
        $host = parse_url($url, PHP_URL_HOST);
        if (!$pinned && (!is_string($host) || !self::isTrustedOAuthHost($host))) {
            return null;
        }
        // SafeHttp: https-only, no private DNS, redirects re-checked per hop.
        $res = SafeHttp::get(
            $url,
            512 * 1024,
            8,
            3,
            ['Accept: application/json', 'User-Agent: FreeSaaS-OAuth/1.0']
        );
        if (!$res['ok']) {
            return null;
        }
        $finalUrl = (string)($res['final_url'] ?? '');
        if ($pinned) {
            if ($finalUrl !== $url) {
                return null;
            }
        } else {
            $finalHost = parse_url($finalUrl, PHP_URL_HOST);
            if (!is_string($finalHost) || !self::isTrustedOAuthHost($finalHost)) {
                return null;
            }
        }
        $decoded = json_decode($res['body'], true);
        return is_array($decoded) ? $decoded : null;
    }

    public static function isPublicClient(array $client): bool
    {
        return empty($client['client_secret_hash']) || !empty($client['public']);
    }

    public static function verifyPkce(string $verifier, string $challenge, string $method): bool
    {
        $verifier = trim($verifier);
        $challenge = trim($challenge);
        $method = strtoupper(trim($method));
        if ($verifier === '' || $challenge === '') {
            return false;
        }
        // Metadata advertises S256 only — reject plain (and unknown methods).
        if ($method === 'S256') {
            $calc = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            return hash_equals($challenge, $calc);
        }
        return false;
    }

    public static function corsHeaders(): void
    {
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, Mcp-Session-Id, Last-Event-ID, MCP-Protocol-Version');
        header('Access-Control-Expose-Headers: Mcp-Session-Id, WWW-Authenticate');
        header('Access-Control-Max-Age: 86400');
    }

    /**
     * Read Authorization from CGI/FPM/nginx safely (header often missing in $_SERVER).
     */
    public static function requestAuthorizationHeader(): string
    {
        foreach ([
            'HTTP_AUTHORIZATION',
            'REDIRECT_HTTP_AUTHORIZATION',
            'HTTP_X_FORWARDED_AUTHORIZATION',
        ] as $key) {
            $v = trim((string)($_SERVER[$key] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    if (strcasecmp((string)$k, 'Authorization') === 0) {
                        return trim((string)$v);
                    }
                }
            }
        }
        return '';
    }

    /**
     * Parse HTTP Basic client auth. Supports URL client_ids (CIMD) that contain ':'.
     *
     * @return array{client_id:string,client_secret:string}
     */
    public static function parseBasicClientAuth(string $authorizationHeader): array
    {
        $out = ['client_id' => '', 'client_secret' => ''];
        if (!preg_match('/^Basic\s+(\S+)/i', trim($authorizationHeader), $bm)) {
            return $out;
        }
        $decoded = base64_decode($bm[1], true);
        if (!is_string($decoded) || $decoded === '') {
            return $out;
        }
        // CIMD / URL client_id: "https://host/...:secret" (secret may be empty)
        if (preg_match('#^(https://\S+):(.*)$#s', $decoded, $um)) {
            $out['client_id'] = $um[1];
            $out['client_secret'] = $um[2];
            return $out;
        }
        if (strpos($decoded, ':') === false) {
            $out['client_id'] = $decoded;
            return $out;
        }
        [$cid, $csec] = explode(':', $decoded, 2);
        $out['client_id'] = $cid;
        $out['client_secret'] = $csec;
        return $out;
    }

    /** RFC 8414 authorization-server metadata. */
    public static function authorizationServerMetadata(): array
    {
        $base = self::publicBaseUrl();
        return [
            'issuer' => $base,
            'authorization_endpoint' => self::authorizeUrl(),
            'token_endpoint' => self::tokenUrl(),
            'revocation_endpoint' => self::revokeUrl(),
            'registration_endpoint' => self::registerUrl(),
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'client_id_metadata_document_supported' => true,
            // Another FreeSaaS may connect by its card (McpPeer).
            'freesaas_card_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
            'scopes_supported' => [self::SCOPE_READ, self::SCOPE_WRITE],
        ];
    }

    /** RFC 9728 protected-resource metadata (MCP resource). */
    public static function protectedResourceMetadata(): array
    {
        $base = self::publicBaseUrl();
        return [
            'resource' => self::mcpUrl(),
            'authorization_servers' => [$base],
            'scopes_supported' => [self::SCOPE_READ, self::SCOPE_WRITE],
            'bearer_methods_supported' => ['header'],
            'resource_documentation' => $base . '/llm/oauth',
        ];
    }

    public static function emitJson(array $payload, int $http = 200): void
    {
        self::corsHeaders();
        http_response_code($http);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** Emit OAuth error JSON and exit. */
    public static function tokenError(string $error, string $description = '', int $http = 400): void
    {
        self::corsHeaders();
        http_response_code($http);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode([
            'error' => $error,
            'error_description' => $description,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * @param array<string,mixed> $payload
     */
    public static function tokenSuccess(array $payload): void
    {
        self::corsHeaders();
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}
