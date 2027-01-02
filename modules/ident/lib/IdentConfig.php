<?php
declare(strict_types=1);

/** Ini-backed settings for ident ([ident] in cfg/modules/ident.ini). */
final class IdentConfig
{
    public const SOT_IDENT = 'ident';
    public const SOT_FREESAAS = 'freesaas';
    public const TRANSPORT_STUB = 'stub';
    public const TRANSPORT_LIVE = 'live';
    public const SOURCE = 'ident';
    public const SCOPE_CRM = 'crm';
    public const SCOPE_IDENTITY = 'identity';

    /** @return array<string, string|int> */
    public static function defaults(): array
    {
        return [
            'pull_enabled' => '1',
            'push_enabled' => '0',
            'appointment_sot' => self::SOT_IDENT,
            'data_scope' => self::SCOPE_CRM,
            'default_operator_id' => 0,
            'transport' => self::TRANSPORT_STUB,
            'connection_code' => 'stub',
            'integration_key' => '',
            'branch_id' => 0,
            'timeout_sec' => 30,
            'ledger_account_id' => 0,
            'ledger_type_id' => 0,
            'ledger_refund_type_id' => 0,
            'worker_token' => 'CHANGE_ME',
        ];
    }

    /** @return array<string, string> */
    public static function formValues(): array
    {
        $out = [];
        foreach (self::defaults() as $key => $default) {
            if (in_array($key, ['pull_enabled', 'push_enabled'], true)) {
                $out[$key] = self::flag($key, $key === 'pull_enabled') ? '1' : '0';
                continue;
            }
            if ($key === 'appointment_sot') {
                $out[$key] = self::appointmentSot();
                continue;
            }
            if ($key === 'data_scope') {
                $out[$key] = self::configuredScope();
                continue;
            }
            if ($key === 'transport') {
                $out[$key] = self::transport();
                continue;
            }
            if (in_array($key, [
                'timeout_sec', 'default_operator_id', 'branch_id',
                'ledger_account_id', 'ledger_type_id', 'ledger_refund_type_id',
            ], true)) {
                $out[$key] = (string)self::int($key, (int)$default);
                continue;
            }
            if (in_array($key, ['integration_key', 'worker_token'], true)) {
                $raw = (string)Config::get('ident', $key, $default);
                $out[$key . '_masked'] = self::maskSecret($raw);
                $out[$key] = '';
                continue;
            }
            $out[$key] = (string)Config::get('ident', $key, $default);
        }
        return $out;
    }

    /** @param array<string,mixed> $post */
    public static function saveFromPost(array $post): void
    {
        if (array_key_exists('pull_enabled', $post)) {
            Config::set('ident', 'pull_enabled', !empty($post['pull_enabled']) ? '1' : '0');
        }
        if (array_key_exists('push_enabled', $post)) {
            Config::set('ident', 'push_enabled', !empty($post['push_enabled']) ? '1' : '0');
        }
        if (array_key_exists('appointment_sot', $post)) {
            $sot = strtolower(trim((string)$post['appointment_sot']));
            Config::set('ident', 'appointment_sot', $sot === self::SOT_FREESAAS ? self::SOT_FREESAAS : self::SOT_IDENT);
        }
        if (array_key_exists('data_scope', $post)) {
            $next = self::normalizeScope((string)$post['data_scope']);
            $cur = self::configuredScope();
            if (self::scopeRank($next) > self::scopeRank($cur) && $next !== self::SCOPE_CRM) {
                if (empty($post['confirm_scope'])) {
                    throw new InvalidArgumentException(t('ident.settings.scope_confirm_needed'));
                }
            }
            Config::set('ident', 'data_scope', $next);
        }
        if (array_key_exists('transport', $post)) {
            $t = strtolower(trim((string)$post['transport']));
            Config::set('ident', 'transport', $t === self::TRANSPORT_LIVE ? self::TRANSPORT_LIVE : self::TRANSPORT_STUB);
        }
        if (array_key_exists('default_operator_id', $post)) {
            Config::set('ident', 'default_operator_id', (string)max(0, (int)$post['default_operator_id']));
        }
        if (array_key_exists('connection_code', $post)) {
            Config::set('ident', 'connection_code', trim((string)$post['connection_code']));
        }
        if (array_key_exists('timeout_sec', $post)) {
            Config::set('ident', 'timeout_sec', (string)max(5, min(120, (int)$post['timeout_sec'])));
        }
        foreach (['branch_id', 'ledger_account_id', 'ledger_type_id', 'ledger_refund_type_id'] as $key) {
            if (array_key_exists($key, $post)) {
                Config::set('ident', $key, (string)max(0, (int)$post[$key]));
            }
        }
        foreach (['integration_key', 'worker_token'] as $secretKey) {
            $incoming = trim((string)($post[$secretKey] ?? ''));
            if ($incoming !== '') {
                Config::set('ident', $secretKey, $incoming);
            }
        }
    }

    public static function flag(string $key, bool $default = true): bool
    {
        $raw = Config::get('ident', $key, $default ? '1' : '0');
        if (is_bool($raw)) {
            return $raw;
        }
        $s = strtolower(trim((string)$raw));
        return !($s === '' || $s === '0' || $s === 'false' || $s === 'off' || $s === 'no');
    }

    public static function int(string $key, int $default): int
    {
        $raw = Config::get('ident', $key, $default);
        return is_numeric($raw) ? (int)$raw : $default;
    }

    public static function string(string $key, string $default = ''): string
    {
        return (string)Config::get('ident', $key, $default);
    }

    public static function pullEnabled(): bool
    {
        return self::flag('pull_enabled', true);
    }

    public static function pushEnabled(): bool
    {
        return self::flag('push_enabled', false);
    }

    public static function appointmentSot(): string
    {
        $sot = strtolower(trim(self::string('appointment_sot', self::SOT_IDENT)));
        return $sot === self::SOT_FREESAAS ? self::SOT_FREESAAS : self::SOT_IDENT;
    }

    public static function appointmentSotIsFreesaas(): bool
    {
        return self::appointmentSot() === self::SOT_FREESAAS;
    }

    public static function configuredScope(): string
    {
        return self::normalizeScope(self::string('data_scope', self::SCOPE_CRM));
    }

    /** Pseudonymized import mode always wins: CRM fields only. */
    public static function effectiveScope(): string
    {
        if (self::pseudonymized()) {
            return self::SCOPE_CRM;
        }
        return self::configuredScope();
    }

    public static function keepIdentity(): bool
    {
        return self::effectiveScope() === self::SCOPE_IDENTITY;
    }

    public static function pseudonymized(): bool
    {
        $path = base_path('modules/import/lib/ImportDataMode.php');
        if (!is_file($path) || !Config::moduleEnabled('import')) {
            return false;
        }
        require_once $path;
        return class_exists('ImportDataMode', false) && ImportDataMode::isPseudonymized();
    }

    public static function transport(): string
    {
        $t = strtolower(trim(self::string('transport', self::TRANSPORT_STUB)));
        return $t === self::TRANSPORT_LIVE ? self::TRANSPORT_LIVE : self::TRANSPORT_STUB;
    }

    public static function isStub(): bool
    {
        return self::transport() === self::TRANSPORT_STUB;
    }

    public static function defaultOperatorId(): int
    {
        return max(0, self::int('default_operator_id', 0));
    }

    public static function connectionCode(): string
    {
        $c = strtolower(trim(self::string('connection_code', 'stub')));
        $c = preg_replace('/[^a-z0-9._-]+/', '-', $c) ?? $c;
        return $c !== '' ? $c : 'stub';
    }

    public static function tenant(): string
    {
        return self::connectionCode();
    }

    public static function integrationKey(): string
    {
        return trim((string)Config::get('ident', 'integration_key', ''));
    }

    public static function integrationKeyConfigured(): bool
    {
        return self::integrationKey() !== '';
    }

    public static function branchId(): int
    {
        return max(0, self::int('branch_id', 0));
    }

    public static function timeoutSec(): int
    {
        return max(5, min(120, self::int('timeout_sec', 30)));
    }

    public static function ledgerReady(): bool
    {
        return self::int('ledger_account_id', 0) > 0 && self::int('ledger_type_id', 0) > 0;
    }

    public static function workerTokenConfigured(): bool
    {
        $t = trim(self::string('worker_token', 'CHANGE_ME'));
        return $t !== '' && $t !== 'CHANGE_ME';
    }

    public static function apiReady(): bool
    {
        if (self::isStub()) {
            return true;
        }
        return self::integrationKeyConfigured();
    }

    public static function serviceUrl(): string
    {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '') {
            return '/ident';
        }
        return ($https ? 'https' : 'http') . '://' . $host . '/ident';
    }

    public static function maskSecret(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === 'CHANGE_ME') {
            return t('ident.settings.secret_empty');
        }
        $len = mb_strlen($raw);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        return mb_substr($raw, 0, 2) . str_repeat('*', min(12, $len - 4)) . mb_substr($raw, -2);
    }

    public static function normalizeScope(string $raw): string
    {
        $s = strtolower(trim($raw));
        if ($s === self::SCOPE_IDENTITY) {
            return $s;
        }
        return self::SCOPE_CRM;
    }

    public static function scopeRank(string $scope): int
    {
        return self::normalizeScope($scope) === self::SCOPE_IDENTITY ? 1 : 0;
    }

    /** @return array<string,mixed> */
    public static function agentSetup(): array
    {
        $missing = [];
        if (!self::isStub() && !self::integrationKeyConfigured()) {
            $missing[] = 'integration_key';
        }
        if (!self::workerTokenConfigured()) {
            $missing[] = 'worker_token';
        }

        $next = [];
        if ($missing !== []) {
            $next[] = 'POST /ident/settings?format=json with missing fields (empty secret = keep previous)';
        }
        $next[] = 'POST /ident?format=json action=ping';
        $next[] = 'POST /ident/import?format=json action=refs&dry_run=1';
        $next[] = 'POST /ident/import?format=json action=schedule&dry_run=1';
        if (self::appointmentSotIsFreesaas()) {
            $next[] = 'appointment_sot=freesaas — enable push_enabled=1 after soak; IDENT pulls GetTickets';
        } else {
            $next[] = 'appointment_sot=ident — FreeSaaS mirrors PostTimeTable; create visits in IDENT until cutover';
        }
        $next[] = 'official IDENT HTTP has no patient catalog or payment export';
        $next[] = 'clinic service URL: ' . self::serviceUrl();

        return [
            'pull_enabled' => self::pullEnabled(),
            'push_enabled' => self::pushEnabled(),
            'appointment_sot' => self::appointmentSot(),
            'data_scope' => self::configuredScope(),
            'effective_scope' => self::effectiveScope(),
            'pseudonymized' => self::pseudonymized(),
            'transport' => self::transport(),
            'connection_code' => self::connectionCode(),
            'api_ready' => self::apiReady(),
            'integration_key_configured' => self::integrationKeyConfigured(),
            'ledger_ready' => self::ledgerReady(),
            'worker_token_configured' => self::workerTokenConfigured(),
            'service_url' => self::serviceUrl(),
            'live_contract' => 'official_http',
            'missing' => $missing,
            'writable_fields' => array_keys(self::defaults()),
            'next_steps' => $next,
        ];
    }
}
