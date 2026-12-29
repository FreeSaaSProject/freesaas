<?php
declare(strict_types=1);

/** Provider-agnostic OAuth start / callback / token refresh. */
final class BankOAuth
{
    private const STATE_KEY = 'banks_oauth_state';

    /**
     * Merge fields into the current OAuth session (consent_id, integration_id).
     *
     * @param array<string,mixed> $patch
     */
    public static function stampSession(array $patch): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $cur = $_SESSION[self::STATE_KEY] ?? [];
        if (!is_array($cur)) {
            $cur = [];
        }
        $_SESSION[self::STATE_KEY] = array_merge($cur, $patch);
    }

    /**
     * @return array{url:string,consent_id:string,state:string,provider:string,sandbox_connection_id?:int,integration_id?:int}
     */
    public static function start(string $provider, int $integrationId = 0): array
    {
        $p = BanksConfig::normalizeProvider($provider);
        if ($p === '') {
            throw new InvalidArgumentException(t('banks.err.provider'));
        }
        BanksEgressIp::assertUsableOrThrow();

        if (!BanksConfig::providerConfigured($p) && $integrationId < 1) {
            throw new RuntimeException(t('banks.err.not_configured'));
        }

        $state = bin2hex(random_bytes(16));
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::STATE_KEY] = [
                'provider' => $p,
                'state' => $state,
                'at' => time(),
                'integration_id' => $integrationId,
            ];
        }

        if (class_exists('EventBus', false)) {
            $hook = EventBus::emit('banks.oauth.start', [
                'provider' => $p,
                'integration_id' => $integrationId,
                'state' => $state,
                'handled' => false,
                'result' => null,
            ]);
            if (!empty($hook['handled']) && is_array($hook['result'] ?? null)) {
                return $hook['result'];
            }
        }

        $begun = self::client($p)::beginAuthorize($state);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION[self::STATE_KEY]['consent_id'] = $begun['consent_id'];
        }
        return [
            'url' => $begun['url'],
            'consent_id' => $begun['consent_id'],
            'state' => $state,
            'provider' => $p,
        ];
    }

    /**
     * Re-confirm an existing OAuth connection in place (keeps its account links).
     * The callback returns the user to $returnPath, a same-site path chosen by the caller.
     *
     * @return array{url:string,consent_id:string,state:string,provider:string}
     */
    public static function reauthorize(int $connectionId, string $returnPath): array
    {
        $conn = BankConnectionsRepository::find($connectionId);
        if (!$conn) {
            throw new RuntimeException(t('banks.err.not_found'));
        }
        if (!preg_match('#^/(?!/)[^\\\\\s]*$#', $returnPath)) {
            throw new InvalidArgumentException(t('banks.err.oauth_state'));
        }
        if (session_status() !== PHP_SESSION_ACTIVE) {
            throw new RuntimeException(t('banks.err.oauth_state'));
        }
        $provider = (string)$conn['provider'];
        if (!empty(BanksConfig::providerCreds($provider)['sandbox'])) {
            throw new RuntimeException(t('banks.err.reauth_unsupported'));
        }
        $started = self::start($provider, (int)($conn['integration_id'] ?? 0));
        if (!empty($started['sandbox_connection_id']) || (string)$started['url'] === '') {
            throw new RuntimeException(t('banks.err.reauth_unsupported'));
        }
        self::stampSession([
            'reauth_connection_id' => $connectionId,
            'return_path' => $returnPath,
        ]);
        return $started;
    }

    /** Return path of a pending re-confirmation, or '' for a regular connect. */
    public static function pendingReturnPath(string $provider): string
    {
        $sess = $_SESSION[self::STATE_KEY] ?? null;
        if (!is_array($sess) || (string)($sess['provider'] ?? '') !== BanksConfig::normalizeProvider($provider)) {
            return '';
        }
        return (string)($sess['return_path'] ?? '');
    }

    /**
     * @return array{connection_id:int,return_path?:string}
     */
    public static function complete(string $provider, string $code, string $state): array
    {
        $p = BanksConfig::normalizeProvider($provider);
        if ($p === '') {
            throw new InvalidArgumentException(t('banks.err.provider'));
        }
        $sess = $_SESSION[self::STATE_KEY] ?? null;
        unset($_SESSION[self::STATE_KEY]);
        if (!is_array($sess)
            || (string)($sess['provider'] ?? '') !== $p
            || (string)($sess['state'] ?? '') !== $state
        ) {
            throw new RuntimeException(t('banks.err.oauth_state'));
        }
        if ($code === '') {
            throw new RuntimeException(t('banks.err.oauth_code'));
        }
        $integrationId = (int)($sess['integration_id'] ?? 0);
        if (class_exists('EventBus', false)) {
            EventBus::emit('banks.oauth.before_exchange', [
                'provider' => $p,
                'integration_id' => $integrationId,
            ]);
        }
        $tokens = self::client($p)::exchangeCode($code);
        $reauthId = (int)($sess['reauth_connection_id'] ?? 0);
        if ($reauthId > 0) {
            self::applyReauth($p, $reauthId, $tokens, (string)($sess['consent_id'] ?? ''));
            return ['connection_id' => $reauthId, 'return_path' => (string)($sess['return_path'] ?? '')];
        }
        $label = BanksConfig::providerLabel($p);
        $sandbox = false;
        if ($integrationId > 0) {
            $int = BanksIntegrationRepository::find($integrationId, true);
            if ($int) {
                $label = (string)($int['label'] ?? $label);
                $sandbox = BanksIntegrationRepository::isSandbox($int);
            }
        }
        $id = BankConnectionsRepository::create([
            'provider' => $p,
            'integration_id' => $integrationId,
            'status' => 'active',
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'expires_at' => $tokens['expires_at'],
            'consent_id' => (string)($sess['consent_id'] ?? ''),
            'label' => $label,
            'user_id' => Auth::userId(),
            'meta' => ['integration_id' => $integrationId, 'sandbox' => $sandbox ? 1 : 0],
        ]);
        if (class_exists('EventBus', false)) {
            EventBus::emit('banks.oauth.after_connect', [
                'provider' => $p,
                'connection_id' => $id,
                'integration_id' => $integrationId,
                'sandbox' => $sandbox,
            ]);
        }
        return ['connection_id' => $id];
    }

    /**
     * @param array{access_token:string,refresh_token:string,expires_at:int} $tokens
     */
    private static function applyReauth(string $provider, int $connectionId, array $tokens, string $consentId): void
    {
        $conn = BankConnectionsRepository::find($connectionId);
        if (!$conn || (string)$conn['provider'] !== $provider) {
            throw new RuntimeException(t('banks.err.not_found'));
        }
        $known = [];
        foreach (BankAccountLinksRepository::forConnection($connectionId) as $link) {
            $known[(string)$link['external_account_id']] = true;
        }
        if ($known !== []) {
            $overlap = false;
            foreach (self::client($provider)::listAccounts($tokens['access_token']) as $remote) {
                if (isset($known[(string)$remote['external_account_id']])) {
                    $overlap = true;
                    break;
                }
            }
            if (!$overlap) {
                throw new RuntimeException(t('banks.err.reauth_mismatch'));
            }
        }
        BankConnectionsRepository::update($connectionId, [
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'expires_at' => $tokens['expires_at'],
            'consent_id' => $consentId,
            'status' => 'active',
        ]);
    }

    /** Ensure access token is fresh; returns token string. */
    public static function accessToken(int $connectionId): string
    {
        $conn = BankConnectionsRepository::find($connectionId, true);
        if (!$conn) {
            throw new RuntimeException(t('banks.err.not_found'));
        }
        $provider = (string)$conn['provider'];
        $integrationId = (int)($conn['integration_id'] ?? 0);
        if (class_exists('EventBus', false)) {
            EventBus::emit('banks.oauth.before_exchange', [
                'provider' => $provider,
                'integration_id' => $integrationId,
            ]);
        }
        $access = (string)($conn['access_token'] ?? '');
        $expires = (int)($conn['expires_at'] ?? 0);
        $refresh = (string)($conn['refresh_token'] ?? '');
        if (class_exists('EventBus', false)) {
            $tok = EventBus::emit('banks.oauth.access_token', [
                'provider' => $provider,
                'connection' => $conn,
                'access_token' => $access,
                'handled' => false,
            ]);
            if (!empty($tok['handled']) && trim((string)($tok['access_token'] ?? '')) !== '') {
                return (string)$tok['access_token'];
            }
        }
        if ($access !== '' && ($expires === 0 || $expires > time() + 30)) {
            return $access;
        }
        if ($refresh === '') {
            throw new RuntimeException(t('banks.err.oauth_token'));
        }
        $tokens = self::client($provider)::refresh($refresh);
        BankConnectionsRepository::update($connectionId, [
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'] !== '' ? $tokens['refresh_token'] : $refresh,
            'expires_at' => $tokens['expires_at'],
            'status' => 'active',
        ]);
        return $tokens['access_token'];
    }

    /** @return list<array{external_account_id:string,account_number:string,currency:string,remote_name:string,meta:array}> */
    public static function fetchRemoteAccounts(int $connectionId): array
    {
        $conn = BankConnectionsRepository::find($connectionId, true);
        if (!$conn) {
            throw new RuntimeException(t('banks.err.not_found'));
        }
        $token = self::accessToken($connectionId);
        return self::client((string)$conn['provider'])::listAccounts($token);
    }

    /**
     * @return list<array{external_id:string,direction:int,amount:float,dt:int,purpose:string,counterparty_name:string,counterparty_inn:string,raw:array}>
     */
    public static function fetchTransactions(
        int $connectionId,
        string $externalAccountId,
        string $dateFrom,
        string $dateTo
    ): array {
        $conn = BankConnectionsRepository::find($connectionId, true);
        if (!$conn) {
            throw new RuntimeException(t('banks.err.not_found'));
        }
        $token = self::accessToken($connectionId);
        return self::client((string)$conn['provider'])::listTransactions(
            $token,
            $externalAccountId,
            $dateFrom,
            $dateTo
        );
    }

    /**
     * Plugin-owned sandbox scope probes (if the provider implements them).
     *
     * @return list<array{scope:string,ok:bool,http:int,path:string,error:string}>
     */
    public static function runScopeProbeOnConnection(int $connectionId, int $integrationId = 0): array
    {
        $conn = BankConnectionsRepository::find($connectionId, true);
        if (!$conn) {
            throw new RuntimeException(t('banks.err.not_found'));
        }
        $iid = $integrationId > 0 ? $integrationId : (int)($conn['integration_id'] ?? 0);
        if ($iid < 1) {
            throw new RuntimeException(t('banks.err.not_configured'));
        }
        if (!class_exists('EventBus', false)) {
            throw new RuntimeException(t('banks.probe.unsupported'));
        }
        $payload = EventBus::emit('banks.oauth.scope_probe', [
            'connection_id' => $connectionId,
            'integration_id' => $iid,
            'provider' => (string)($conn['provider'] ?? ''),
            'handled' => false,
            'results' => [],
        ]);
        if (empty($payload['handled'])) {
            throw new RuntimeException(t('banks.probe.unsupported'));
        }
        $results = $payload['results'] ?? [];
        return is_array($results) ? $results : [];
    }

    /** @return class-string */
    private static function client(string $provider): string
    {
        $p = BanksConfig::normalizeProvider($provider);
        if ($p !== '' && class_exists('BankProviders', false)) {
            $meta = BankProviders::meta($p);
            $cls = is_array($meta) ? trim((string)($meta['client_class'] ?? '')) : '';
            if ($cls !== '' && class_exists($cls, false)) {
                return $cls;
            }
        }
        throw new InvalidArgumentException(t('banks.err.provider'));
    }
}
