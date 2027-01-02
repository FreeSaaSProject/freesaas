<?php
declare(strict_types=1);

final class Auth
{
    private const SESSION_NAME_PREFIX = 'freesaas';
    private const GC_MIN_SECONDS = 86400;
    private const REMEMBER_DAYS_DEFAULT = 7;
    private const IDLE_MINUTES_DEFAULT = 120;
    private const GUARD_SECONDS_DEFAULT = 60;
    private const REGEN_SECONDS = 1800;

    /** Nesting depth of Auth::runAs — skips idle/guard logout while impersonating. */
    private static int $runAsDepth = 0;

    /** Last Auth::check / runSessionGuard failure reason (empty when ok). */
    private static string $lastCheckFail = '';

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (!empty($_SESSION['user_id']) && !empty($_SESSION['remember'])) {
                self::touchSessionCookie();
            }
            return;
        }
        $name = self::sessionCookieName();
        session_name($name);
        // Drop legacy flat "freesaas" cookie so parent-domain leftovers cannot fight the host cookie.
        if ($name !== self::SESSION_NAME_PREFIX) {
            self::expireLegacySessionCookie();
        }
        // Own dir per host: shared-hosting /tmp GC and multi-vhost installs.
        // UpdateEngine never overwrites var/.
        self::ensureSessionSavePath();
        // GC must cover the longest cookie; remember flag is known only after start.
        self::applySessionIni(self::rememberLifetimeSeconds());
        session_set_cookie_params(self::cookieParams(0));
        $staleCookie = self::resolveDuplicateSessionCookie($name);
        session_start();
        if ($staleCookie !== null) {
            // After session_start: PHP drops earlier Set-Cookie headers with the session name.
            setcookie($name, '', self::setCookieOptions(time() - 42000, $staleCookie));
        }
        if (!empty($_SESSION['user_id']) && !empty($_SESSION['remember'])) {
            self::touchSessionCookie();
        }
    }

    /**
     * Cookie name scoped to this install/host (e.g. freesaas_admin_example_com).
     * Priority: app.session_name → slug(session_cookie_domain) → slug(HTTP_HOST) → freesaas.
     * Parent Domain cookies still share one name across admin/public of the same install.
     */
    public static function sessionCookieName(): string
    {
        if (class_exists('Config', false)) {
            $custom = strtolower(trim((string)Config::get('app', 'session_name', '')));
            if ($custom !== '' && preg_match('/^[a-z0-9_]{1,48}$/', $custom)) {
                return $custom;
            }
        }
        $slug = self::sessionScopeSlug();
        if ($slug === '') {
            return self::SESSION_NAME_PREFIX;
        }
        return self::SESSION_NAME_PREFIX . '_' . $slug;
    }

    /**
     * Scope for cookie name + session files: effective cookie Domain (if set) else HTTP_HOST.
     * Using Domain keeps admin_host + public_host on one install sharing a session.
     * Foreign public hosts (e.g. shop.example.net while Domain=example.com) fall back to HTTP_HOST.
     */
    private static function sessionScopeSlug(): string
    {
        $raw = self::effectiveSessionCookieDomain();
        if ($raw === '') {
            $raw = (string)($_SERVER['HTTP_HOST'] ?? '');
        }
        return self::hostSlug($raw);
    }

    /**
     * Configured session Domain only when HTTP_HOST is that domain or a subdomain.
     * Otherwise browsers reject Set-Cookie (e.g. shop.example.net + Domain=example.com) —
     * cart/CSRF break because the session never sticks.
     */
    public static function effectiveSessionCookieDomain(): string
    {
        if (!class_exists('Config', false)) {
            return '';
        }
        $raw = self::normalizeSessionCookieDomain(
            (string)Config::get('app', 'session_cookie_domain', '')
        );
        if ($raw === '' || !preg_match('/^\.?[a-z0-9.-]+$/i', $raw) || strpos($raw, '/') !== false) {
            return '';
        }
        $bare = strtolower(ltrim($raw, '.'));
        $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
        if (strpos($host, ':') !== false) {
            $host = explode(':', $host, 2)[0];
        }
        if ($host === '' || $bare === '') {
            return '';
        }
        $hostOk = hash_equals($bare, $host)
            || (strlen($host) > strlen($bare) + 1
                && substr($host, -(strlen($bare) + 1)) === '.' . $bare);
        if (!$hostOk) {
            return '';
        }

        return $raw;
    }

    /** Sanitize host/domain to a-z0-9_ (max ~40 chars). */
    private static function hostSlug(string $host = ''): string
    {
        if ($host === '') {
            $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        }
        $host = strtolower(trim($host));
        if ($host === '') {
            return '';
        }
        if ($host[0] === '.') {
            $host = substr($host, 1);
        }
        if (strpos($host, ':') !== false) {
            $host = explode(':', $host, 2)[0];
        }
        $slug = preg_replace('/[^a-z0-9]+/', '_', $host) ?? '';
        $slug = trim($slug, '_');
        if ($slug === '') {
            return '';
        }
        if (strlen($slug) > 40) {
            $slug = substr($slug, 0, 24) . '_' . substr(hash('sha256', $host), 0, 8);
        }
        return $slug;
    }

    /**
     * Same cookie name stored twice (host-only + Domain=…) after a session_cookie_domain change.
     * Browsers send the older one first and PHP reads only that, so a dead id wins on every
     * request: a fresh session each hit, CSRF never matches, cart always empty.
     * Resume the id that still has a session file; returns cookie params of the variant
     * we no longer set, so the caller can expire it.
     *
     * @return array{lifetime:int,path:string,domain:string,secure:bool,httponly:bool,samesite:string}|null
     */
    private static function resolveDuplicateSessionCookie(string $name): ?array
    {
        $values = [];
        foreach (explode(';', (string)($_SERVER['HTTP_COOKIE'] ?? '')) as $pair) {
            $eq = strpos($pair, '=');
            if ($eq === false || trim(substr($pair, 0, $eq)) !== $name) {
                continue;
            }
            $val = trim(substr($pair, $eq + 1));
            if (preg_match('/^[a-zA-Z0-9,-]{22,256}$/', $val) === 1) {
                $values[] = $val;
            }
        }
        if (count(array_unique($values)) < 2) {
            return null;
        }

        $params = self::cookieParams(0);
        $stale = $params;
        if ($params['domain'] !== '') {
            $stale['domain'] = '';
        } else {
            $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
            $stale['domain'] = explode(':', $host, 2)[0];
        }
        $stale = $stale['domain'] !== $params['domain'] ? $stale : null;

        if (ini_get('session.save_handler') !== 'files') {
            return $stale;
        }
        $dir = (string)session_save_path();
        $dir = $dir !== '' ? $dir : sys_get_temp_dir();
        if (strpos($dir, ';') !== false) {
            $parts = explode(';', $dir);
            $dir = (string)end($parts);
        }
        foreach ($values as $val) {
            if (is_file(rtrim($dir, '/') . '/sess_' . $val)) {
                session_id($val);
                break;
            }
        }
        return $stale;
    }

    /** Expire pre-host-scoped session cookie (name "freesaas"). */
    private static function expireLegacySessionCookie(): void
    {
        if (!isset($_COOKIE[self::SESSION_NAME_PREFIX])) {
            return;
        }
        $params = self::cookieParams(0);
        setcookie(self::SESSION_NAME_PREFIX, '', self::setCookieOptions(time() - 42000, $params));
        unset($_COOKIE[self::SESSION_NAME_PREFIX]);
    }

    /** Put PHP session files under var/sessions[/host] (isolated from system /tmp). */
    private static function ensureSessionSavePath(): void
    {
        if (!function_exists('base_path')) {
            return;
        }
        $slug = self::sessionScopeSlug();
        $dir = $slug !== ''
            ? base_path('var/sessions/' . $slug)
            : base_path('var/sessions');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            session_save_path($dir);
        }
    }

    /** @return array{lifetime:int,path:string,domain:string,secure:bool,httponly:bool,samesite:string} */
    private static function cookieParams(int $lifetime): array
    {
        return [
            'lifetime' => $lifetime,
            'path' => '/',
            'domain' => self::effectiveSessionCookieDomain(),
            'secure' => self::isHttps(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    /**
     * Options for setcookie(); omits empty Domain so the cookie is host-only.
     *
     * @return array{expires:int,path:string,secure:bool,httponly:bool,samesite:string,domain?:string}
     */
    private static function setCookieOptions(int $expires, array $params): array
    {
        $opts = [
            'expires' => $expires,
            'path' => $params['path'],
            'secure' => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'],
        ];
        if ($params['domain'] !== '') {
            $opts['domain'] = $params['domain'];
        }
        return $opts;
    }

    public static function normalizeSessionCookieDomain(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, '://') !== false) {
            $host = (string)(parse_url($raw, PHP_URL_HOST) ?: '');
            $raw = $host !== '' ? $host : $raw;
        }
        if (strpos($raw, '/') !== false) {
            $raw = explode('/', $raw, 2)[0];
        }
        if (strpos($raw, ':') !== false && preg_match('/:\d+$/', $raw)) {
            $raw = preg_replace('/:\d+$/', '', $raw) ?? $raw;
        }

        return $raw;
    }

    /**
     * Empty string clears the setting. Non-empty must be a host/domain (optional leading dot).
     *
     * @throws InvalidArgumentException
     */
    public static function validateSessionCookieDomain(string $raw): string
    {
        $raw = self::normalizeSessionCookieDomain($raw);
        if ($raw === '') {
            return '';
        }
        if (!preg_match('/^\.?[a-z0-9.-]+$/i', $raw) || strpos($raw, '..') !== false) {
            throw new InvalidArgumentException(t('core.settings.session.err.cookie_domain'));
        }
        $bare = ltrim($raw, '.');
        if ($bare === '' || strpos($bare, '.') === false) {
            if (isset($raw[0]) && $raw[0] === '.') {
                throw new InvalidArgumentException(t('core.settings.session.err.cookie_domain_parent'));
            }
        }

        return $raw;
    }

    /** Suggest parent Domain when admin_host and public_host share a registrable suffix. */
    public static function suggestSessionCookieDomain(string $adminHost, string $publicHost): string
    {
        $adminHost = self::normalizeSessionCookieDomain($adminHost);
        $publicHost = self::normalizeSessionCookieDomain($publicHost);
        if ($adminHost === '' || $publicHost === '' || strcasecmp($adminHost, $publicHost) === 0) {
            return '';
        }
        $a = explode('.', $adminHost);
        $b = explode('.', $publicHost);
        $common = [];
        while ($a !== [] && $b !== []) {
            $la = $a[count($a) - 1];
            $lb = $b[count($b) - 1];
            if (strcasecmp($la, $lb) !== 0) {
                break;
            }
            array_unshift($common, $la);
            array_pop($a);
            array_pop($b);
        }
        if (count($common) < 2) {
            return '';
        }

        return '.' . implode('.', $common);
    }

    /**
     * Optional fixed cookie name (a-z0-9_, max 48). Empty = freesaas_<host-or-domain-slug>.
     *
     * @throws InvalidArgumentException
     */
    public static function validateSessionName(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '') {
            return '';
        }
        if (!preg_match('/^[a-z0-9_]{1,48}$/', $raw)) {
            throw new InvalidArgumentException(t('core.settings.session.err.session_name'));
        }

        return $raw;
    }

    private static function isHttps(): bool
    {
        if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
            return true;
        }
        $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remote !== '' && self::remoteIsTrustedProxy($remote)) {
            $fwd = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
            return $fwd === 'https';
        }
        return false;
    }

    private static function rememberDays(): int
    {
        $raw = class_exists('Config', false)
            ? (int)Config::get('app', 'session_remember_days', (string)self::REMEMBER_DAYS_DEFAULT)
            : self::REMEMBER_DAYS_DEFAULT;
        return max(1, min(365, $raw > 0 ? $raw : self::REMEMBER_DAYS_DEFAULT));
    }

    private static function rememberLifetimeSeconds(): int
    {
        return self::rememberDays() * 86400;
    }

    /** Idle timeout (seconds). 0 = disabled. */
    private static function idleSeconds(): int
    {
        $raw = class_exists('Config', false)
            ? (int)Config::get('app', 'session_idle_minutes', (string)self::IDLE_MINUTES_DEFAULT)
            : self::IDLE_MINUTES_DEFAULT;
        if ($raw < 0) {
            $raw = self::IDLE_MINUTES_DEFAULT;
        }
        // Cap at 7 days; 0 disables idle check.
        return max(0, min(7 * 86400, $raw * 60));
    }

    private static function guardIntervalSeconds(): int
    {
        $raw = class_exists('Config', false)
            ? (int)Config::get('app', 'session_guard_seconds', (string)self::GUARD_SECONDS_DEFAULT)
            : self::GUARD_SECONDS_DEFAULT;

        return max(5, min(600, $raw > 0 ? $raw : self::GUARD_SECONDS_DEFAULT));
    }

    private static function applySessionIni(int $lifetimeSeconds): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        // File GC must cover remember cookie; idle is enforced in check().
        $gc = max(self::GC_MIN_SECONDS, $lifetimeSeconds);
        ini_set('session.gc_maxlifetime', (string)$gc);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
    }

    /** Sliding refresh of the session cookie when "remember me" is on. */
    public static function touchSessionCookie(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE || session_id() === '') {
            return;
        }
        $lifetime = self::rememberLifetimeSeconds();
        $params = self::cookieParams($lifetime);
        setcookie(session_name(), session_id(), self::setCookieOptions(time() + $lifetime, $params));
    }

    private static function clearSessionCookie(): void
    {
        $params = self::cookieParams(0);
        setcookie(session_name(), '', self::setCookieOptions(time() - 42000, $params));
    }

    /** Why the last Auth::check() returned false (empty when the last check passed). */
    public static function lastCheckFail(): string
    {
        return self::$lastCheckFail;
    }

    /**
     * @param bool $forceGuard Skip throttle (unsafe methods / capability routes).
     */
    public static function check(bool $forceGuard = false): bool
    {
        self::$lastCheckFail = '';
        if (empty($_SESSION['user_id'])) {
            self::$lastCheckFail = 'no_session';

            return false;
        }
        // Bot / agent impersonation just loaded the user from DB — do not idle-logout
        // or re-run session guard (auth_epoch / cookie regen) mid-callback.
        if (self::$runAsDepth > 0) {
            return true;
        }
        $now = time();
        // "Remember me" opts out of idle logout: cookie lifetime (session_remember_days)
        // is the long bound. Without remember, idle still applies (default 120 min).
        $remember = !empty($_SESSION['remember']);
        $idle = self::idleSeconds();
        if (!$remember && $idle > 0) {
            $seen = (int)($_SESSION['_seen_at'] ?? 0);
            if ($seen > 0 && ($now - $seen) > $idle) {
                self::$lastCheckFail = 'idle';
                self::logout();

                return false;
            }
        }

        $guardAt = (int)($_SESSION['_guard_at'] ?? 0);
        $due = $forceGuard || ($now - $guardAt) >= self::guardIntervalSeconds();
        if ($due) {
            if (!self::runSessionGuard()) {
                return false;
            }
        }

        $_SESSION['_seen_at'] = $now;

        // Periodic session id rotation (fixation). Skip on mutating requests even when
        // Auth::can()/capability() call check(false) after Router's check(true) — otherwise
        // a mid-POST regenerate would race cookie/session state before Csrf::verify.
        // CSRF token is NOT rotated here (login/logout only) so multi-tab forms stay valid.
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $unsafeMethod = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        if (!$forceGuard && !$unsafeMethod) {
            $regenAt = (int)($_SESSION['_regen_at'] ?? 0);
            if ($regenAt > 0 && ($now - $regenAt) >= self::REGEN_SECONDS) {
                // After output (CLI checks / early echo) regenerate_id cannot run — still bump stamp.
                if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
                    session_regenerate_id(true);
                    // session_set_cookie_params was lifetime=0; without this, regenerate
                    // replaces the sliding remember cookie with a browser-session cookie.
                    if ($remember) {
                        self::touchSessionCookie();
                    }
                }
                $_SESSION['_regen_at'] = $now;
            }
        }

        if (empty($_SESSION['user_id'])) {
            self::$lastCheckFail = 'session_cleared';

            return false;
        }

        return true;
    }

    /**
     * Reload enabled / auth_epoch / permissions from DB. Returns false → logged out.
     */
    private static function runSessionGuard(): bool
    {
        $uid = (int)($_SESSION['user_id'] ?? 0);
        if ($uid < 1) {
            self::$lastCheckFail = 'no_session';
            self::logout();

            return false;
        }
        try {
            $row = self::fetchGuardRow($uid);
        } catch (Throwable $e) {
            // DB blip: keep session, retry next interval.
            AppLog::warn('auth', 'session guard: ' . $e->getMessage());

            return true;
        }
        if ($row === null || (string)($row['enabled'] ?? '') !== '1') {
            self::$lastCheckFail = $row === null ? 'user_missing' : 'disabled';
            self::logout();

            return false;
        }
        $expire = (int)($row['expire'] ?? 0);
        if ($expire > 0 && $expire < time()) {
            self::$lastCheckFail = 'expired';
            self::logout();

            return false;
        }
        if (Database::columnExists('base_users', 'auth_epoch')) {
            $dbEpoch = (int)($row['auth_epoch'] ?? 0);
            $sessEpoch = (int)($_SESSION['auth_epoch'] ?? 0);
            if ($dbEpoch !== $sessEpoch) {
                self::$lastCheckFail = 'auth_epoch';
                self::logout();

                return false;
            }
            $_SESSION['auth_epoch'] = $dbEpoch;
        }

        // Soft refresh: revoked permissions / role flags apply without epoch bump.
        $permissions = [];
        $raw = $row['status'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $un = @unserialize($raw, ['allowed_classes' => false]);
            if (is_array($un) && isset($un['permissions']) && is_array($un['permissions'])) {
                foreach ($un['permissions'] as $k => $v) {
                    $permissions[(string)$k] = (int)$v;
                }
            }
        }
        $_SESSION['permissions'] = $permissions;
        $_SESSION['login'] = (string)($row['login'] ?? $_SESSION['login'] ?? '');
        $_SESSION['user_name'] = (string)($row['name'] ?? $_SESSION['user_name'] ?? '');
        self::setStatusContext((int)($row['ID_STATUS'] ?? 0), (int)($row['ID_STATUS2'] ?? 0));
        $_SESSION['_guard_at'] = time();

        return true;
    }

    /** @return array<string,mixed>|null */
    public static function fetchGuardRow(int $userId): ?array
    {
        if ($userId < 1 || !Database::tableExists('base_users')) {
            return null;
        }
        $cols = 'id, login, name, ID_STATUS, status, enabled, expire';
        if (Database::columnExists('base_users', 'ID_STATUS2')) {
            $cols .= ', ID_STATUS2';
        }
        if (Database::columnExists('base_users', 'auth_epoch')) {
            $cols .= ', auth_epoch';
        }
        $st = Database::pdo()->prepare(
            "SELECT $cols FROM base_users WHERE id = ? LIMIT 1"
        );
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * Invalidate all live sessions for this user (auth_epoch++).
     * If the actor is that user, keep their current session by syncing the new epoch.
     */
    public static function bumpAuthEpoch(int $userId): int
    {
        if ($userId < 1 || !Database::tableExists('base_users')) {
            return 0;
        }
        if (!Database::columnExists('base_users', 'auth_epoch')) {
            return 0;
        }
        Database::pdo()->prepare(
            'UPDATE base_users SET auth_epoch = auth_epoch + 1 WHERE id = ?'
        )->execute([$userId]);
        $st = Database::pdo()->prepare('SELECT auth_epoch FROM base_users WHERE id = ? LIMIT 1');
        $st->execute([$userId]);
        $epoch = (int)$st->fetchColumn();
        if (session_status() === PHP_SESSION_ACTIVE && self::userId() === $userId) {
            $_SESSION['auth_epoch'] = $epoch;
            $_SESSION['_guard_at'] = time();
        }
        // Lets token-based surfaces (OAuth/MCP) drop their grants; no listeners = no-op.
        if (class_exists('EventBus', false)) {
            EventBus::emit('core.auth.epoch_bumped', ['user_id' => $userId, 'epoch' => $epoch]);
        }

        return $epoch;
    }

    public static function userId(): int
    {
        return (int)($_SESSION['user_id'] ?? 0);
    }

    public static function loginName(): string
    {
        return (string)($_SESSION['login'] ?? '');
    }

    public static function displayName(): string
    {
        return (string)($_SESSION['user_name'] ?? self::loginName());
    }

    public static function statusId(): int
    {
        return (int)($_SESSION['status_id'] ?? 0);
    }

    public static function statusId2(): int
    {
        return (int)($_SESSION['status_id2'] ?? 0);
    }

    /** @return array<string,int> */
    public static function statusFlags(): array
    {
        $f = $_SESSION['status_flags'] ?? null;
        if (is_array($f) && $f !== []) {
            return $f;
        }
        // Lazy hydrate for sessions started before status_flags existed.
        $sid = self::statusId();
        if ($sid > 0) {
            $fetched = self::mergedStatusFlags($sid, self::statusId2());
            $_SESSION['status_flags'] = $fetched;
            return $fetched;
        }
        return is_array($f) ? $f : [];
    }

    /** Load role flags into session: primary status widened by secondary (ID_STATUS2). */
    public static function setStatusContext(int $statusId, int $statusId2 = 0): void
    {
        $_SESSION['status_id'] = $statusId;
        $_SESSION['status_id2'] = $statusId2;
        $_SESSION['status_flags'] = self::mergedStatusFlags($statusId, $statusId2);
    }

    /**
     * Secondary status only grants: a flag set there is added to the primary set.
     * Never grants SUPERADMIN_ACCESS. Restriction flags lift only when both statuses lack them
     * (EVT_MY_ONLY); other restrictions, ENABLED and ID_* columns stay from the primary status.
     *
     * @return array<string,int>
     */
    public static function mergedStatusFlags(int $statusId, int $statusId2 = 0): array
    {
        $flags = self::fetchStatusFlags($statusId);
        if ($statusId2 < 1 || $statusId2 === $statusId || $flags === []) {
            return $flags;
        }
        $extra = self::fetchStatusFlags($statusId2);
        if ($extra === []) {
            return $flags;
        }
        $primaryOnly = ['SUPERADMIN_ACCESS', 'ENABLED', 'FASTAUTH_WORKTIME_ONLY', 'DISABLE_NON_PROCEDURE_TIME', 'PAY_DAILY'];
        foreach ($extra as $key => $value) {
            if (in_array($key, $primaryOnly, true) || strncmp($key, 'ID_', 3) === 0) {
                continue;
            }
            if ($key === 'EVT_MY_ONLY') {
                $flags[$key] = min((int)($flags[$key] ?? 0), $value);
                continue;
            }
            if ($value > 0 && (int)($flags[$key] ?? 0) < 1) {
                $flags[$key] = $value;
            }
        }
        return $flags;
    }

    /** @return array<string,int> */
    public static function fetchStatusFlags(int $statusId): array
    {
        if ($statusId < 1 || !Database::tableExists('base_admin_statuses')) {
            return [];
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_admin_statuses WHERE ID = ? LIMIT 1');
        $st->execute([$statusId]);
        $row = $st->fetch();
        if (!$row) {
            return [];
        }
        $out = [];
        foreach ($row as $k => $v) {
            if (!is_string($k) || $k === 'ID' || $k === 'NAME') {
                continue;
            }
            if (is_numeric($v) || $v === null || $v === '') {
                $out[$k] = (int)$v;
            }
        }
        return $out;
    }

    public static function isSuperAdmin(): bool
    {
        $flags = self::statusFlags();
        if ($flags !== []) {
            return !empty($flags['SUPERADMIN_ACCESS']);
        }
        $sid = self::statusId();
        if ($sid < 1 || !Database::tableExists('base_admin_statuses')) {
            return false;
        }
        $fetched = self::fetchStatusFlags($sid);
        return !empty($fetched['SUPERADMIN_ACCESS']);
    }

    /**
     * Role capability from base_admin_statuses.
     * Superadmin always passes. Otherwise requires flag > 0 in session status_flags.
     */
    public static function capability(string $flag): bool
    {
        if (!self::check()) {
            return false;
        }
        if (self::isSuperAdmin()) {
            return true;
        }
        $flags = self::statusFlags();
        return !empty($flags[$flag]);
    }

    /** @return array<string,int> */
    public static function permissions(): array
    {
        $p = $_SESSION['permissions'] ?? [];
        return is_array($p) ? $p : [];
    }

    /**
     * Route access from personal settings blob (module.perm keys).
     * Superadmin always passes, even when personal module permissions are empty or off.
     */
    public static function can(string $permission): bool
    {
        if (!self::check()) {
            return false;
        }
        if (self::isSuperAdmin()) {
            return true;
        }
        $perms = self::permissions();
        return !empty($perms[$permission]);
    }

    /**
     * Why can($permission) would fail — for bot/agent diagnostics (no side effects).
     * Call while the candidate session is still intact (e.g. inside Auth::runAs).
     *
     * @return array{user_id:int,login:string,check:bool,superadmin:bool,personal:bool,why:string}
     */
    public static function accessProbe(string $permission): array
    {
        $uid = self::userId();
        $login = self::loginName();
        $fail = self::$lastCheckFail;
        $checkOk = $uid > 0 && (self::$runAsDepth > 0 || $fail === '');
        if ($uid > 0 && self::$runAsDepth === 0 && $fail === '') {
            // Do not re-enter check() here (would logout again); trust caller state.
            $checkOk = true;
        }
        $super = $uid > 0 && self::isSuperAdmin();
        $personal = $uid > 0 && self::hasPersonalPermission($permission);
        $why = 'ok';
        if ($uid < 1) {
            $why = $fail !== '' ? 'check_' . $fail : 'no_session';
        } elseif ($fail !== '') {
            $why = 'check_' . $fail;
        } elseif (!$super && !$personal) {
            $why = 'no_perm';
        }
        return [
            'user_id' => $uid,
            'login' => $login,
            'check' => $checkOk,
            'superadmin' => $super,
            'personal' => $personal,
            'why' => $why,
            'check_fail' => $fail,
        ];
    }

    /**
     * True if personal blob grants this key (no superadmin bypass).
     * Used for menu filtering and “opened via superadmin” notices.
     */
    public static function hasPersonalPermission(string $permission): bool
    {
        return !empty(self::permissions()[$permission]);
    }

    /**
     * Sidebar / menu visibility. Unlike can(), respects personal checkboxes even for superadmin,
     * so high-privilege users can hide unused modules from the rail.
     * Until namespaced permissions are saved, superadmin sees all; others see nothing.
     */
    public static function canSeeInMenu(string $permission): bool
    {
        if (!self::check()) {
            return false;
        }
        if (self::hasNamespacedPermissions()) {
            return self::hasPersonalPermission($permission);
        }
        return self::isSuperAdmin();
    }

    /**
     * True when the session blob already has FreeSaaS screen permissions (`module.perm`).
     * Shape check only — any key with a bare "." (e.g. `api.php`) must not count.
     */
    public static function hasNamespacedPermissions(): bool
    {
        foreach (self::permissions() as $k => $_) {
            if (preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*$/', (string)$k) === 1) {
                return true;
            }
        }
        return false;
    }

    /** Failed attempts before temporary lockout. */
    public const LOCK_THRESHOLD = 5;

    /** Lockout duration in minutes. */
    public const LOCK_MINUTES = 15;

    /** Minimum password length for ordinary staff. */
    public const PASSWORD_MIN = 8;

    /** Minimum password length for SUPERADMIN_ACCESS roles. */
    public const PASSWORD_MIN_SUPER = 10;

    /**
     * Preferred password_hash algorithm (argon2id when available).
     *
     * @return string|int
     */
    public static function preferredAlgo()
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    /**
     * Legacy FreeSaaS / oper hash: sha1(md5(plain . salts.site)).
     * Read-only — never write new passwords with this.
     * Do not rotate salts.site: it is required to verify remaining legacy rows.
     */
    public static function legacyHash(string $plain): string
    {
        $salt = (string)Config::get('salts', 'site', '');

        return sha1(md5($plain . $salt));
    }

    public static function isLegacyHash(string $stored): bool
    {
        return (bool)preg_match('/^[0-9a-f]{40}$/i', $stored);
    }

    /** Write path: modern password_hash (argon2id or bcrypt). */
    public static function hashPassword(string $plain): string
    {
        $hash = password_hash($plain, self::preferredAlgo());
        if (!is_string($hash) || $hash === '') {
            throw new RuntimeException('password_hash failed');
        }

        return $hash;
    }

    public static function verifyPassword(string $plain, string $stored): bool
    {
        $stored = (string)$stored;
        if ($stored === '') {
            return false;
        }
        if (self::isLegacyHash($stored)) {
            return hash_equals(strtolower($stored), self::legacyHash($plain));
        }

        return password_verify($plain, $stored);
    }

    public static function needsRehash(string $stored): bool
    {
        if (self::isLegacyHash($stored)) {
            return true;
        }

        return password_needs_rehash($stored, self::preferredAlgo());
    }

    /**
     * Server-side password policy. Returns null when OK, else i18n key suffix
     * under core.password.policy.* (too_short / too_short_super).
     */
    public static function passwordPolicyError(string $plain, bool $requireStrong = false): ?string
    {
        $min = $requireStrong ? self::PASSWORD_MIN_SUPER : self::PASSWORD_MIN;
        if (strlen($plain) < $min) {
            return $requireStrong ? 'too_short_super' : 'too_short';
        }

        return null;
    }

    /**
     * Dummy hash using preferredAlgo() so missing-login timing matches
     * modern wrong-password verifies (not a fixed bcrypt string).
     */
    private static function dummyPasswordHash(): string
    {
        static $hash = null;
        if (!is_string($hash) || $hash === '') {
            $hash = password_hash("\0freesaas-dummy-never-match", self::preferredAlgo());
            if (!is_string($hash) || $hash === '') {
                $hash = password_hash("\0freesaas-dummy-never-match", PASSWORD_BCRYPT);
            }
        }

        return is_string($hash) ? $hash : '';
    }

    /**
     * @return 'ok'|'bad_credentials'|'locked'|'expired'|'disabled'
     */
    public static function attemptStatus(string $login, string $password, bool $remember = true): string
    {
        $status = self::attemptStatusCore($login, $password, $remember);
        if ($status !== 'ok' && trim($login) !== '' && trim($password) !== '') {
            // Hook for journals/alerts (listeners decide what to keep; the login field may hold a mistyped password).
            EventBus::emit('core.auth.login_failed', ['login' => trim($login), 'status' => $status]);
        }

        return $status;
    }

    /**
     * @return 'ok'|'bad_credentials'|'locked'|'expired'|'disabled'
     */
    private static function attemptStatusCore(string $login, string $password, bool $remember = true): string
    {
        if (!Database::tableExists('base_users')) {
            return 'bad_credentials';
        }
        $login = trim($login);
        $password = trim($password);
        if ($login === '' || $password === '') {
            return 'bad_credentials';
        }

        // Per-IP budget (file bucket). Same opaque response as bad password.
        if (self::isIpThrottled()) {
            self::verifyPassword($password, self::dummyPasswordHash());

            return 'bad_credentials';
        }

        $cols = 'id, login, password, name, ID_STATUS, status, enabled, expire, retries';
        if (Database::columnExists('base_users', 'ID_STATUS2')) {
            $cols .= ', ID_STATUS2';
        }
        if (Database::columnExists('base_users', 'locale')) {
            $cols .= ', locale';
        }
        if (Database::columnExists('base_users', 'locked_until')) {
            $cols .= ', locked_until';
        }
        if (Database::columnExists('base_users', 'auth_epoch')) {
            $cols .= ', auth_epoch';
        }
        $st = Database::pdo()->prepare(
            "SELECT $cols FROM base_users WHERE login = ? LIMIT 1"
        );
        $st->execute([$login]);
        $row = $st->fetch();

        // Expired lock leftover: clear retries so the next failures get a full budget.
        if (is_array($row) && !self::isLockedRow($row)
            && isset($row['locked_until']) && $row['locked_until'] !== null && (string)$row['locked_until'] !== ''
        ) {
            self::clearLoginFailures((int)$row['id']);
            $row['locked_until'] = null;
            $row['retries'] = 0;
        }

        // Locked before password check — no oracle (correct password must not differ).
        if (is_array($row) && self::isLockedRow($row)) {
            self::verifyPassword($password, self::dummyPasswordHash());

            return 'locked';
        }

        // Always verify (dummy hash when login missing) for roughly constant timing.
        $dummy = self::dummyPasswordHash();
        $stored = is_array($row) ? (string)$row['password'] : $dummy;
        if ($stored === '') {
            $stored = $dummy;
        }
        $passwordOk = self::verifyPassword($password, $stored);

        if (!is_array($row) || !$passwordOk) {
            if (is_array($row) && !$passwordOk) {
                self::recordFailedLogin((int)$row['id']);
            }
            self::noteIpFailure();

            return 'bad_credentials';
        }

        // Password correct — safe to explain why login cannot proceed.
        if ((string)$row['enabled'] !== '1') {
            return 'disabled';
        }
        $expire = (int)$row['expire'];
        if ($expire > 0 && $expire < time()) {
            return 'expired';
        }

        self::clearLoginFailures((int)$row['id']);
        self::clearIpThrottle();

        if (self::needsRehash((string)$row['password'])) {
            try {
                if (class_exists('UsersRepository', false)) {
                    UsersRepository::updatePasswordHash((int)$row['id'], self::hashPassword($password));
                } else {
                    $upd = Database::pdo()->prepare('UPDATE base_users SET password = ? WHERE id = ?');
                    $upd->execute([self::hashPassword($password), (int)$row['id']]);
                }
            } catch (Throwable $e) {
                // Login still succeeds; rehash can retry next time.
                AppLog::warn('auth', 'rehash failed user=' . (int)$row['id'] . ' ' . $e->getMessage(), ['user_id' => (int)$row['id']]);
            }
        }

        self::establishSession($row, $remember);

        return 'ok';
    }

    /**
     * i18n key for the login form error. With `[app] login_uniform_errors=1` a lockout is shown
     * as plain bad credentials so the form does not confirm that a login exists (absent = legacy).
     */
    public static function loginErrorKey(string $status): string
    {
        $uniform = (string)Config::get('app', 'login_uniform_errors', '0') === '1';
        $map = [
            'locked' => $uniform ? 'core.login.error.bad_credentials' : 'core.login.error.locked',
            'expired' => 'core.login.error.expired',
            'disabled' => 'core.login.error.disabled',
            'bad_credentials' => 'core.login.error.bad_credentials',
        ];

        return $map[$status] ?? 'core.login.error.bad_credentials';
    }

    public static function attempt(string $login, string $password, bool $remember = true): bool
    {
        return self::attemptStatus($login, $password, $remember) === 'ok';
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function isLockedRow(array $row): bool
    {
        if (!isset($row['locked_until']) || $row['locked_until'] === null || $row['locked_until'] === '') {
            return false;
        }
        $ts = strtotime((string)$row['locked_until']);

        return $ts !== false && $ts > time();
    }

    /** @return array{retries:int,locked_until:?string}|null */
    private static function fetchLockState(int $userId): ?array
    {
        if ($userId <= 0 || !Database::columnExists('base_users', 'locked_until')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT retries, locked_until FROM base_users WHERE id = ? LIMIT 1'
        );
        $st->execute([$userId]);
        $row = $st->fetch();

        return is_array($row) ? $row : null;
    }

    private static function recordFailedLogin(int $userId): void
    {
        if ($userId <= 0 || !Database::tableExists('base_users')) {
            return;
        }
        $hasLock = Database::columnExists('base_users', 'locked_until');
        $hasLast = Database::columnExists('base_users', 'last_failed_at');
        $threshold = self::LOCK_THRESHOLD;
        $minutes = self::LOCK_MINUTES;
        // MySQL evaluates SET left→right using already-updated columns, so after
        // `retries = retries + 1` the IF must use `retries >= ?` (not retries+1)
        // or the lock fires one attempt early.
        if ($hasLock && $hasLast) {
            $sql = 'UPDATE base_users SET
                retries = LEAST(255, retries + 1),
                last_failed_at = NOW(),
                locked_until = IF(retries >= ?, DATE_ADD(NOW(), INTERVAL ? MINUTE), locked_until)
                WHERE id = ?';
            Database::pdo()->prepare($sql)->execute([$threshold, $minutes, $userId]);
        } elseif ($hasLock) {
            $sql = 'UPDATE base_users SET
                retries = LEAST(255, retries + 1),
                locked_until = IF(retries >= ?, DATE_ADD(NOW(), INTERVAL ? MINUTE), locked_until)
                WHERE id = ?';
            Database::pdo()->prepare($sql)->execute([$threshold, $minutes, $userId]);
        } else {
            Database::pdo()->prepare(
                'UPDATE base_users SET retries = LEAST(255, retries + 1) WHERE id = ?'
            )->execute([$userId]);
        }
    }

    private static function clearLoginFailures(int $userId): void
    {
        if ($userId <= 0 || !Database::tableExists('base_users')) {
            return;
        }
        $sets = ['retries = 0'];
        if (Database::columnExists('base_users', 'locked_until')) {
            $sets[] = 'locked_until = NULL';
        }
        if (Database::columnExists('base_users', 'last_failed_at')) {
            $sets[] = 'last_failed_at = NULL';
        }
        Database::pdo()->prepare(
            'UPDATE base_users SET ' . implode(', ', $sets) . ' WHERE id = ?'
        )->execute([$userId]);
    }

    /**
     * Establish session from a loaded user row (password login or one-time link).
     *
     * @param array<string,mixed> $row
     */
    public static function establishSession(array $row, bool $remember = true): void
    {
        $permissions = [];
        $raw = $row['status'] ?? null;
        if (is_string($raw) && $raw !== '') {
            $un = @unserialize($raw, ['allowed_classes' => false]);
            if (is_array($un) && isset($un['permissions']) && is_array($un['permissions'])) {
                foreach ($un['permissions'] as $k => $v) {
                    $permissions[(string)$k] = (int)$v;
                }
            }
        }

        // logout()/session_destroy() may have closed the session (e.g. demo
        // auto-login after idle/guard fail). Restart before regenerate.
        self::startSession();
        if (session_status() === PHP_SESSION_ACTIVE && session_id() !== '' && !headers_sent()) {
            session_regenerate_id(true);
        }

        $_SESSION['user_id'] = (int)$row['id'];
        $_SESSION['login'] = (string)$row['login'];
        $_SESSION['user_name'] = (string)$row['name'];
        $_SESSION['permissions'] = $permissions;
        $_SESSION['remember'] = $remember ? 1 : 0;
        $_SESSION['auth_epoch'] = Database::columnExists('base_users', 'auth_epoch')
            ? (int)($row['auth_epoch'] ?? 0)
            : 0;
        $now = time();
        $_SESSION['_seen_at'] = $now;
        $_SESSION['_guard_at'] = $now;
        $_SESSION['_regen_at'] = $now;
        self::setStatusContext((int)$row['ID_STATUS'], (int)($row['ID_STATUS2'] ?? 0));

        $userLocale = I18n::normalize(isset($row['locale']) ? (string)$row['locale'] : null);
        if ($userLocale !== null) {
            $_SESSION['locale'] = $userLocale;
            I18n::setLocale($userLocale);
            I18n::persistCookie($userLocale);
        }

        if ($remember) {
            self::touchSessionCookie();
        } else {
            $params = self::cookieParams(0);
            if (!headers_sent()) {
                setcookie(session_name(), session_id(), self::setCookieOptions(0, $params));
            }
        }

        if (class_exists('Csrf', false)) {
            Csrf::rotate();
        }

        EventBus::emit('core.auth.after_login', [
            'user_id' => (int)$row['id'],
            'login' => (string)$row['login'],
        ]);
    }

    /** Clear lockout counters (CLI / admin). */
    public static function unlockUser(int $userId): bool
    {
        if ($userId <= 0 || !Database::tableExists('base_users')) {
            return false;
        }
        self::clearLoginFailures($userId);

        return true;
    }

    public static function logout(): void
    {
        $uid = self::userId();
        if ($uid > 0) {
            EventBus::emit('core.auth.before_logout', ['user_id' => $uid]);
        }
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (ini_get('session.use_cookies') && !headers_sent()) {
                self::clearSessionCookie();
            }
            session_destroy();
        }
    }

    /** Current Auth::runAs nesting (0 = normal request). */
    public static function runAsDepth(): int
    {
        return self::$runAsDepth;
    }

    /**
     * Before exit() during runAs (AgentHttp::emit): discard session writes so the
     * borrowed identity is not persisted into the browser session cookie.
     * PHP skips finally blocks on exit, so callers must invoke this explicitly.
     */
    public static function discardSessionWriteIfRunAs(): void
    {
        if (self::$runAsDepth < 1) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            // Abort keeps the on-disk session as it was at session_start (pre-runAs).
            session_abort();
        }
    }

    /**
     * Client IP for login throttle.
     * Honours X-Forwarded-For only when REMOTE_ADDR is listed in app.trusted_proxies
     * (comma-separated IPs or CIDR). Otherwise clients can spoof the throttle key.
     */
    private static function clientIp(): string
    {
        $remote = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        if ($remote !== '' && self::remoteIsTrustedProxy($remote)) {
            $fwd = trim((string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
            if ($fwd !== '') {
                $parts = explode(',', $fwd);
                $ip = trim($parts[0]);
                if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
                    return $ip;
                }
            }
        }

        return $remote !== '' ? $remote : '0.0.0.0';
    }

    /** Client IP honouring app.trusted_proxies (same rule as the login throttle). */
    public static function requestIp(): string
    {
        return self::clientIp();
    }

    /** True when $ip matches app.trusted_proxies (exact IP or CIDR). */
    private static function remoteIsTrustedProxy(string $ip): bool
    {
        if (!class_exists('Config', false) || !filter_var($ip, FILTER_VALIDATE_IP)) {
            return false;
        }
        $raw = trim((string)Config::get('app', 'trusted_proxies', ''));
        if ($raw === '') {
            return false;
        }
        foreach (preg_split('/\s*,\s*/', $raw) ?: [] as $entry) {
            $entry = trim((string)$entry);
            if ($entry === '') {
                continue;
            }
            if (strpos($entry, '/') !== false) {
                if (self::ipInCidr($ip, $entry)) {
                    return true;
                }
                continue;
            }
            if ($ip === $entry) {
                return true;
            }
        }
        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2) {
            return false;
        }
        $subnet = trim($parts[0]);
        $mask = (int)$parts[1];
        if (!filter_var($subnet, FILTER_VALIDATE_IP) || $mask < 0) {
            return false;
        }
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $bits = strlen($ipBin) * 8;
        if ($mask > $bits) {
            return false;
        }
        $bytes = intdiv($mask, 8);
        $rem = $mask % 8;
        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }
        if ($rem === 0) {
            return true;
        }
        $maskByte = chr((0xFF << (8 - $rem)) & 0xFF);
        return ($ipBin[$bytes] & $maskByte) === ($subBin[$bytes] & $maskByte);
    }

    private static function ipThrottlePath(): string
    {
        $dir = function_exists('base_path') ? base_path('var/auth_throttle') : (sys_get_temp_dir() . '/freesaas_auth_throttle');
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $key = hash('sha256', self::clientIp());

        return rtrim($dir, '/\\') . '/' . $key . '.json';
    }

    /** Max failed logins per IP inside the lock window before opaque refusal. */
    private const IP_THROTTLE_MAX = 30;

    private static function isIpThrottled(): bool
    {
        $path = self::ipThrottlePath();
        if (!is_file($path)) {
            return false;
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return false;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return false;
        }
        $until = (int)($data['until'] ?? 0);
        $count = (int)($data['count'] ?? 0);
        if ($until > 0 && $until < time()) {
            @unlink($path);

            return false;
        }

        return $count >= self::IP_THROTTLE_MAX && $until >= time();
    }

    private static function noteIpFailure(): void
    {
        $path = self::ipThrottlePath();
        $count = 0;
        $until = time() + (self::LOCK_MINUTES * 60);
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($data)) {
                $prevUntil = (int)($data['until'] ?? 0);
                if ($prevUntil >= time()) {
                    $count = (int)($data['count'] ?? 0);
                    $until = max($until, $prevUntil);
                }
            }
        }
        $count++;
        @file_put_contents(
            $path,
            json_encode(['count' => $count, 'until' => $until], JSON_UNESCAPED_UNICODE),
            LOCK_EX
        );
    }

    private static function clearIpThrottle(): void
    {
        $path = self::ipThrottlePath();
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Temporarily assume another staff user for in-request work (e.g. bot harness).
     * Restores previous session identity afterwards. Does not emit login/logout events.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function runAs(int $userId, callable $fn)
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('Auth::runAs requires user id');
        }
        self::startSession();

        $cols = 'id, login, name, ID_STATUS, status, enabled, expire';
        if (Database::columnExists('base_users', 'ID_STATUS2')) {
            $cols .= ', ID_STATUS2';
        }
        if (Database::columnExists('base_users', 'locale')) {
            $cols .= ', locale';
        }
        if (Database::columnExists('base_users', 'auth_epoch')) {
            $cols .= ', auth_epoch';
        }
        $st = Database::pdo()->prepare(
            "SELECT $cols FROM base_users WHERE id = ? AND enabled = '1' LIMIT 1"
        );
        $st->execute([$userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('Auth::runAs: user not found or disabled');
        }
        // Same eligibility as login / session guard: an expired account must not act via bots/robots.
        $expire = (int)($row['expire'] ?? 0);
        if ($expire > 0 && $expire < time()) {
            throw new RuntimeException('Auth::runAs: user not found or disabled');
        }

        $permissions = [];
        $raw = $row['status'] ?? null;
        if (is_string($raw) && $raw !== '' && class_exists('UsersRepository', false)) {
            $permissions = UsersRepository::decodePermissions($raw);
        } elseif (is_string($raw) && $raw !== '') {
            $un = @unserialize($raw, ['allowed_classes' => false]);
            if (is_array($un) && isset($un['permissions']) && is_array($un['permissions'])) {
                foreach ($un['permissions'] as $k => $v) {
                    $permissions[(string)$k] = (int)$v;
                }
            }
        }

        // Include auth_epoch / activity stamps so Auth::can() → check() → session guard
        // does not treat a fresh runAs session as stale (auth_epoch 0 vs DB) and logout.
        // active_branch_id is per-identity: the assumed user gets its own default branch
        // (BranchContext recomputes it lazily from the assumed user's ACL and prefs).
        $keys = [
            'user_id', 'login', 'user_name', 'permissions', 'status_id', 'status_id2',
            'status_flags', 'locale', 'auth_epoch', '_seen_at', '_guard_at',
            'active_branch_id', // BranchContext::SESSION_KEY (module may be disabled)
        ];
        $backup = [];
        foreach ($keys as $k) {
            $backup[$k] = array_key_exists($k, $_SESSION) ? $_SESSION[$k] : null;
        }
        $hadLocale = array_key_exists('locale', $_SESSION);

        $now = time();
        // Fresh branch scope for the assumed identity (never inherit the caller's branch).
        unset($_SESSION['active_branch_id']);
        $_SESSION['user_id'] = (int)$row['id'];
        $_SESSION['login'] = (string)$row['login'];
        $_SESSION['user_name'] = (string)$row['name'];
        $_SESSION['permissions'] = $permissions;
        $_SESSION['auth_epoch'] = Database::columnExists('base_users', 'auth_epoch')
            ? (int)($row['auth_epoch'] ?? 0)
            : 0;
        $_SESSION['_seen_at'] = $now;
        $_SESSION['_guard_at'] = $now;
        self::setStatusContext((int)$row['ID_STATUS'], (int)($row['ID_STATUS2'] ?? 0));
        if (isset($row['locale']) && class_exists('I18n', false)) {
            $userLocale = I18n::normalize((string)$row['locale']);
            if ($userLocale !== null) {
                $_SESSION['locale'] = $userLocale;
                I18n::setLocale($userLocale);
            }
        }

        self::$runAsDepth++;
        try {
            return $fn();
        } finally {
            self::$runAsDepth = max(0, self::$runAsDepth - 1);
            foreach ($keys as $k) {
                if ($backup[$k] === null && ($k !== 'locale' || !$hadLocale)) {
                    unset($_SESSION[$k]);
                } else {
                    $_SESSION[$k] = $backup[$k];
                }
            }
            if ($hadLocale && isset($backup['locale']) && is_string($backup['locale']) && class_exists('I18n', false)) {
                I18n::setLocale($backup['locale']);
            }
        }
    }

    /**
     * Platform system bot staff id (`connect.robot_id` in cfg/config.ini).
     * Used as author for news/comments/report tickets and auto-DPS (fund accruals, etc.).
     */
    public static function robotConfiguredId(): int
    {
        $id = (int)Config::get('connect', 'robot_id', 0);
        if ($id > 0) {
            return $id;
        }
        // One-shot legacy from funds.ini (pre-unification).
        $legacy = (int)Config::get('funds', 'bot_user_id', 0);
        return $legacy > 0 ? $legacy : 0;
    }

    /** Effective robot: configured → first SUPERADMIN director → 0. */
    public static function robotId(): int
    {
        $id = self::robotConfiguredId();
        if ($id > 0) {
            return $id;
        }
        return self::firstDirectorId();
    }

    public static function setRobotId(int $userId): void
    {
        Config::set('connect', 'robot_id', (string)max(0, $userId));
    }

    public static function firstDirectorId(): int
    {
        if (!Database::tableExists('base_users') || !Database::tableExists('base_admin_statuses')) {
            return 0;
        }
        $st = Database::pdo()->query(
            "SELECT u.id FROM base_users u
             INNER JOIN base_admin_statuses s ON s.ID = u.ID_STATUS
             WHERE u.enabled = '1' AND s.SUPERADMIN_ACCESS > 0
             ORDER BY u.id ASC LIMIT 1"
        );
        return $st ? (int)$st->fetchColumn() : 0;
    }

    /** Copy funds.ini bot_user_id → connect.robot_id when platform key empty. */
    public static function migrateLegacyRobotId(): void
    {
        if ((int)Config::get('connect', 'robot_id', 0) > 0) {
            return;
        }
        $legacy = (int)Config::get('funds', 'bot_user_id', 0);
        if ($legacy > 0) {
            self::setRobotId($legacy);
        }
    }

    /**
     * Ensure connect.robot_id points at a staff row used as author id only.
     * Intentionally left disabled (no login) — objects are attributed to the id, nobody signs in as the bot.
     * Creates hidden login `system` (enabled=0) when missing (bootstrap / health repair).
     *
     * @return array{id:int,created:bool,bound:bool}
     */
    public static function ensureRobotUser(): array
    {
        self::migrateLegacyRobotId();
        if (!class_exists('UsersRepository', false) || !Database::tableExists('base_users')) {
            return ['id' => 0, 'created' => false, 'bound' => false];
        }

        $configured = self::robotConfiguredId();
        if ($configured > 0) {
            $row = UsersRepository::find($configured);
            if ($row !== null) {
                return ['id' => $configured, 'created' => false, 'bound' => false];
            }
        }

        foreach (['system', 'robot'] as $login) {
            $byLogin = UsersRepository::findByLogin($login);
            if ($byLogin === null) {
                continue;
            }
            $id = (int)$byLogin['id'];
            self::setRobotId($id);
            return ['id' => $id, 'created' => false, 'bound' => true];
        }

        $statusId = self::ensureBotStatusId();
        if ($statusId < 1) {
            $statusId = self::firstDirectorId() > 0
                ? (int)(UsersRepository::find(self::firstDirectorId())['ID_STATUS'] ?? 0)
                : 0;
        }
        if ($statusId < 1) {
            return ['id' => 0, 'created' => false, 'bound' => false];
        }

        $password = bin2hex(random_bytes(16));
        $id = UsersRepository::create([
            'login' => 'system',
            'password_plain' => $password,
            'name' => 'System',
            // Disabled: attribution only — Auth::check() must refuse this login.
            'enabled' => '0',
            'ID_STATUS' => $statusId,
            'IS_HIDDEN' => 1,
            'NOT_IN_TEAM' => 1,
            'status_blob' => UsersRepository::encodeStatusBlob(null, []),
        ]);
        self::setRobotId($id);
        return ['id' => $id, 'created' => true, 'bound' => true];
    }

    /** Staff role for the system bot (no SUPERADMIN_ACCESS). */
    private static function ensureBotStatusId(): int
    {
        if (!Database::tableExists('base_admin_statuses') || !class_exists('StatusesRepository', false)) {
            return 0;
        }
        $pdo = Database::pdo();
        $st = $pdo->query(
            "SELECT ID FROM base_admin_statuses
             WHERE ENABLED > 0 AND (NAME = 'System' OR NAME = 'Bot')
             ORDER BY ID ASC LIMIT 1"
        );
        $id = $st ? (int)$st->fetchColumn() : 0;
        if ($id > 0) {
            return $id;
        }
        if (Database::columnExists('base_admin_statuses', 'SUPERADMIN_ACCESS')) {
            $st = $pdo->query(
                'SELECT ID FROM base_admin_statuses
                 WHERE ENABLED > 0 AND SUPERADMIN_ACCESS = 0
                 ORDER BY ID ASC LIMIT 1'
            );
            $id = $st ? (int)$st->fetchColumn() : 0;
            if ($id > 0) {
                return $id;
            }
        }
        try {
            return StatusesRepository::create([
                'NAME' => 'System',
                'ENABLED' => 1,
                'SUPERADMIN_ACCESS' => 0,
                'CONTROL_ACCESS' => 0,
            ]);
        } catch (Throwable $e) {
            return 0;
        }
    }
}
