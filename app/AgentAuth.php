<?php
declare(strict_types=1);

/**
 * Token gate for HTTP /agent/* API (shared hosting without SSH).
 * Config: app.agent_token in cfg/config.ini (never commit real values).
 *
 * Break-glass: valid var/setup.key unlocks POST /agent/rescue and /agent/bootstrap only
 * (AgentAuth::assertToken($allowSetupKey=true)). Virgin installs are NOT open:
 * pre-set app.agent_token (FTP) or upload setup.key — see docs/agents/install.md.
 * Docs that claim anonymous GET /agent or POST /agent/bootstrap are obsolete.
 *
 * Auth: header X-FreeSaaS-Agent-Token or Authorization: Bearer only (never ?token=).
 * Dump download may use a short-lived HMAC sig in the query (see signDumpFile).
 */
final class AgentAuth
{
    public const HEADER = 'HTTP_X_FREESAAS_AGENT_TOKEN';

    /** Default TTL for signed dump download URLs (seconds). */
    public const DUMP_SIG_TTL = 900;

    /** How the last dump-file request authenticated: agent | signed | ''. */
    private static string $dumpAccessVia = '';

    /** True after assertToken() accepted the platform agent token on this request. */
    private static bool $tokenAccepted = false;

    /** Platform /agent/* already passed the agent token (no staff session). */
    public static function tokenAccepted(): bool
    {
        return self::$tokenAccepted;
    }

    public static function configuredToken(): string
    {
        return trim((string)Config::get('app', 'agent_token', ''));
    }

    public static function isConfigured(): bool
    {
        $t = self::configuredToken();
        return $t !== '' && $t !== 'CHANGE_ME';
    }

    /** Scoped token for /cron/tick + /cron/status only (app.cron_token). */
    public static function configuredCronToken(): string
    {
        return trim((string)Config::get('app', 'cron_token', ''));
    }

    public static function isCronTokenConfigured(): bool
    {
        $t = self::configuredCronToken();
        return $t !== '' && $t !== 'CHANGE_ME';
    }

    /** Random secret for agent_token / cron_token (hex, 48 chars). */
    public static function generateToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    /**
     * Gate for /cron/tick and /cron/status: app.cron_token, or legacy app.agent_token
     * (host crontabs created before cron_token keep working).
     */
    public static function assertCronToken(): void
    {
        $cron = self::isCronTokenConfigured() ? self::configuredCronToken() : '';
        $agent = self::isConfigured() ? self::configuredToken() : '';
        if ($cron === '' && $agent === '') {
            self::deny(503, 'cron_token not configured (set app.cron_token in cfg/config.ini)');
        }
        self::denyIfThrottled();
        $got = self::providedToken();
        if ($got !== '') {
            if ($cron !== '' && hash_equals($cron, $got)) {
                return;
            }
            if ($agent !== '' && hash_equals($agent, $got)) {
                return;
            }
        }
        self::failAttempt();
    }

    /**
     * Read token from header only (X-FreeSaaS-Agent-Token or Authorization: Bearer).
     * Query/body ?token= is intentionally ignored (leaks into logs / Referer).
     */
    public static function providedToken(): string
    {
        $got = trim((string)($_SERVER[self::HEADER] ?? ''));
        if ($got !== '') {
            return $got;
        }
        $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($auth === '' && function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            if (is_array($headers)) {
                foreach ($headers as $k => $v) {
                    if (strcasecmp((string)$k, 'Authorization') === 0) {
                        $auth = (string)$v;
                        break;
                    }
                }
            }
        }
        if (preg_match('/^Bearer\s+(\S+)/i', $auth, $m)) {
            return trim($m[1]);
        }
        return '';
    }

    /**
     * Gate for /agent/* routes.
     *
     * @param bool $allowSetupKey accept valid SetupKey as break-glass
     */
    public static function assertToken(bool $allowSetupKey = false): void
    {
        if ($allowSetupKey && SetupKey::verify()) {
            return;
        }
        if (!self::isConfigured()) {
            $hint = 'set app.agent_token in cfg/config.ini';
            if (AgentOps::isVirginInstall()) {
                $hint .= ' (or upload var/setup.key and POST /agent/bootstrap with X-FreeSaaS-Setup-Key)';
            }
            self::deny(503, 'agent_token not configured (' . $hint . ')');
        }
        self::denyIfThrottled();
        $expected = self::configuredToken();
        $got = self::providedToken();
        if ($got === '' || !hash_equals($expected, $got)) {
            self::failAttempt();
        }
        self::$tokenAccepted = true;
    }

    /**
     * Worker/job token from the query string or form body (legacy fallback next to the X-* header).
     * `[app] worker_token_header_only=1` disables it: URLs end up in access logs and proxies.
     * Absent key = legacy behaviour, so existing edge workers keep working.
     */
    public static function queryToken(string $key = 'token'): string
    {
        if ((string)Config::get('app', 'worker_token_header_only', '0') === '1') {
            return '';
        }
        return (string)($_GET[$key] ?? $_POST[$key] ?? '');
    }

    /** Failed token attempts per client IP inside THROTTLE_WINDOW before HTTP 429. */
    public const THROTTLE_MAX = 20;
    public const THROTTLE_WINDOW = 900;

    private static function throttlePath(string $ip): string
    {
        $dir = base_path('var/auth_throttle');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return rtrim($dir, '/\\') . '/agent-' . hash('sha256', $ip) . '.json';
    }

    public static function isThrottled(string $ip, ?int $now = null): bool
    {
        $now = $now ?? time();
        $path = self::throttlePath($ip);
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return false;
        }
        $first = (int)($data['first'] ?? 0);
        if ($first < 1 || $now - $first > self::THROTTLE_WINDOW) {
            @unlink($path);
            return false;
        }
        return (int)($data['count'] ?? 0) >= self::THROTTLE_MAX;
    }

    public static function noteFailure(string $ip, ?int $now = null): void
    {
        $now = $now ?? time();
        $path = self::throttlePath($ip);
        $raw = is_file($path) ? @file_get_contents($path) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $first = is_array($data) ? (int)($data['first'] ?? 0) : 0;
        $count = is_array($data) ? (int)($data['count'] ?? 0) : 0;
        if ($first < 1 || $now - $first > self::THROTTLE_WINDOW) {
            $first = $now;
            $count = 0;
        }
        @file_put_contents($path, json_encode(['first' => $first, 'count' => $count + 1]), LOCK_EX);
    }

    public static function clearThrottle(string $ip): void
    {
        $path = self::throttlePath($ip);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function clientIp(): string
    {
        if (class_exists('Auth', false)) {
            return Auth::requestIp();
        }
        $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        return $remote !== '' ? $remote : '0.0.0.0';
    }

    private static function denyIfThrottled(): void
    {
        if (self::isThrottled(self::clientIp())) {
            header('Retry-After: ' . self::THROTTLE_WINDOW);
            self::deny(429, 'too many failed attempts, retry later');
        }
    }

    private static function failAttempt(): void
    {
        $ip = self::clientIp();
        self::noteFailure($ip);
        $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        EventBus::emit('core.agent.auth_failed', [
            'path' => $path,
            'throttled' => self::isThrottled($ip),
            'window_sec' => self::THROTTLE_WINDOW,
        ]);
        self::deny(401, 'unauthorized');
    }

    /**
     * Gate for GET /agent/db/dump/file: agent header/Bearer OR valid short-lived dump sig.
     */
    public static function assertDumpFileAccess(): void
    {
        if (!self::isConfigured()) {
            self::deny(503, 'agent_token not configured');
        }
        self::denyIfThrottled();
        $expected = self::configuredToken();
        $got = self::providedToken();
        if ($got !== '' && hash_equals($expected, $got)) {
            self::$dumpAccessVia = 'agent';
            return;
        }
        if (self::verifyDumpFileSig()) {
            self::$dumpAccessVia = 'signed';
            return;
        }
        self::failAttempt();
    }

    /**
     * Build HMAC query params for a dump download URL (no raw agent_token in the URL).
     *
     * @return array{exp:int,sig:string}|null
     */
    public static function signDumpFile(string $file, int $ttl = self::DUMP_SIG_TTL): ?array
    {
        if (!self::isConfigured()) {
            return null;
        }
        $file = basename(str_replace(["\0", '\\'], '', $file));
        if ($file === '' || !preg_match('/^[A-Za-z0-9._-]+\.sql(\.gz)?$/i', $file)) {
            return null;
        }
        $ttl = max(60, min(86400, $ttl));
        $exp = time() + $ttl;
        $sig = hash_hmac('sha256', 'dump|' . $file . '|' . (string)$exp, self::configuredToken());
        return ['exp' => $exp, 'sig' => $sig];
    }

    public static function dumpAccessVia(): string
    {
        return self::$dumpAccessVia;
    }

    public static function verifyDumpFileSig(): bool
    {
        if (!self::isConfigured()) {
            return false;
        }
        $file = basename(str_replace(["\0", '\\'], '', (string)($_GET['file'] ?? '')));
        $exp = (int)($_GET['exp'] ?? 0);
        $sig = (string)($_GET['sig'] ?? '');
        if ($file === '' || $exp < 1 || $sig === '') {
            return false;
        }
        if ($exp < time()) {
            return false;
        }
        // Reject absurd far-future timestamps (max 24h from now).
        if ($exp > time() + 86400) {
            return false;
        }
        if (!preg_match('/^[A-Za-z0-9._-]+\.sql(\.gz)?$/i', $file)) {
            return false;
        }
        $expect = hash_hmac('sha256', 'dump|' . $file . '|' . (string)$exp, self::configuredToken());
        return hash_equals($expect, $sig);
    }

    private static function deny(int $code, string $message): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }
}
