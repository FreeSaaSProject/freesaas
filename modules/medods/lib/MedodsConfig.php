<?php
declare(strict_types=1);

/** Ini-backed settings for medods ([medods] in cfg/modules/medods.ini). */
final class MedodsConfig
{
    public const SOT_MEDODS = 'medods';
    public const SOT_FREESAAS = 'freesaas';
    public const TRANSPORT_STUB = 'stub';
    public const TRANSPORT_LIVE = 'live';
    public const SOURCE = 'medods';
    public const SCOPE_CRM = 'crm';
    public const SCOPE_IDENTITY = 'identity';
    public const SCOPE_CLINICAL = 'clinical';

    /** @return array<string, string|int> */
    public static function defaults(): array
    {
        return [
            'pull_enabled' => '1',
            'push_enabled' => '0',
            'appointment_sot' => self::SOT_MEDODS,
            'data_scope' => self::SCOPE_CRM,
            'default_operator_id' => 0,
            'transport' => self::TRANSPORT_STUB,
            'connection_code' => 'stub',
            'api_base_url' => 'https://beta-latest.medods.ru/api/v2',
            'api_identity' => '',
            'api_secret' => '',
            'clinic_id' => 0,
            'appointment_type_id' => 0,
            'appointment_source_id' => 0,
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
                'timeout_sec', 'default_operator_id', 'clinic_id',
                'appointment_type_id', 'appointment_source_id',
                'ledger_account_id', 'ledger_type_id', 'ledger_refund_type_id',
            ], true)) {
                $out[$key] = (string)self::int($key, (int)$default);
                continue;
            }
            if (in_array($key, ['api_identity', 'api_secret', 'worker_token'], true)) {
                $raw = (string)Config::get('medods', $key, $default);
                $out[$key . '_masked'] = self::maskSecret($raw);
                $out[$key] = '';
                continue;
            }
            $out[$key] = (string)Config::get('medods', $key, $default);
        }
        return $out;
    }

    /** @param array<string,mixed> $post */
    public static function saveFromPost(array $post): void
    {
        if (array_key_exists('pull_enabled', $post)) {
            Config::set('medods', 'pull_enabled', !empty($post['pull_enabled']) ? '1' : '0');
        }
        if (array_key_exists('push_enabled', $post)) {
            Config::set('medods', 'push_enabled', !empty($post['push_enabled']) ? '1' : '0');
        }
        if (array_key_exists('appointment_sot', $post)) {
            $sot = strtolower(trim((string)$post['appointment_sot']));
            Config::set('medods', 'appointment_sot', $sot === self::SOT_FREESAAS ? self::SOT_FREESAAS : self::SOT_MEDODS);
        }
        if (array_key_exists('data_scope', $post)) {
            $next = self::normalizeScope((string)$post['data_scope']);
            $cur = self::configuredScope();
            if (self::scopeRank($next) > self::scopeRank($cur) && $next !== self::SCOPE_CRM) {
                if (empty($post['confirm_scope'])) {
                    throw new InvalidArgumentException(t('medods.settings.scope_confirm_needed'));
                }
            }
            Config::set('medods', 'data_scope', $next);
        }
        if (array_key_exists('transport', $post)) {
            $t = strtolower(trim((string)$post['transport']));
            Config::set('medods', 'transport', $t === self::TRANSPORT_LIVE ? self::TRANSPORT_LIVE : self::TRANSPORT_STUB);
        }
        foreach (['default_operator_id', 'clinic_id', 'appointment_type_id', 'appointment_source_id'] as $key) {
            if (array_key_exists($key, $post)) {
                Config::set('medods', $key, (string)max(0, (int)$post[$key]));
            }
        }
        foreach (['connection_code', 'api_base_url'] as $key) {
            if (array_key_exists($key, $post)) {
                Config::set('medods', $key, trim((string)$post[$key]));
            }
        }
        if (array_key_exists('timeout_sec', $post)) {
            Config::set('medods', 'timeout_sec', (string)max(5, min(120, (int)$post['timeout_sec'])));
        }
        foreach (['ledger_account_id', 'ledger_type_id', 'ledger_refund_type_id'] as $key) {
            if (array_key_exists($key, $post)) {
                Config::set('medods', $key, (string)max(0, (int)$post[$key]));
            }
        }
        foreach (['api_identity', 'api_secret', 'worker_token'] as $secretKey) {
            $incoming = trim((string)($post[$secretKey] ?? ''));
            if ($incoming !== '') {
                Config::set('medods', $secretKey, $incoming);
            }
        }
    }

    public static function flag(string $key, bool $default = true): bool
    {
        $raw = Config::get('medods', $key, $default ? '1' : '0');
        if (is_bool($raw)) {
            return $raw;
        }
        $s = strtolower(trim((string)$raw));
        return !($s === '' || $s === '0' || $s === 'false' || $s === 'off' || $s === 'no');
    }

    public static function int(string $key, int $default): int
    {
        $raw = Config::get('medods', $key, $default);
        return is_numeric($raw) ? (int)$raw : $default;
    }

    public static function string(string $key, string $default = ''): string
    {
        return (string)Config::get('medods', $key, $default);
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
        $sot = strtolower(trim(self::string('appointment_sot', self::SOT_MEDODS)));
        return $sot === self::SOT_FREESAAS ? self::SOT_FREESAAS : self::SOT_MEDODS;
    }

    public static function appointmentSotIsFreesaas(): bool
    {
        return self::appointmentSot() === self::SOT_FREESAAS;
    }

    public static function configuredScope(): string
    {
        return self::normalizeScope(self::string('data_scope', self::SCOPE_CRM));
    }

    /** Pseudonymized import mode always wins: CRM fields only, no protocols. */
    public static function effectiveScope(): string
    {
        if (self::pseudonymized()) {
            return self::SCOPE_CRM;
        }
        return self::configuredScope();
    }

    public static function keepIdentity(): bool
    {
        $s = self::effectiveScope();
        return $s === self::SCOPE_IDENTITY || $s === self::SCOPE_CLINICAL;
    }

    public static function keepClinical(): bool
    {
        return self::effectiveScope() === self::SCOPE_CLINICAL;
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

    public static function clinicId(): int
    {
        return max(0, self::int('clinic_id', 0));
    }

    public static function appointmentTypeId(): int
    {
        return max(0, self::int('appointment_type_id', 0));
    }

    public static function appointmentSourceId(): int
    {
        return max(0, self::int('appointment_source_id', 0));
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

    public static function apiBaseUrl(): string
    {
        $u = rtrim(trim(self::string('api_base_url', (string)self::defaults()['api_base_url'])), '/');
        return $u !== '' ? $u : (string)self::defaults()['api_base_url'];
    }

    public static function apiIdentity(): string
    {
        return trim(self::string('api_identity'));
    }

    public static function apiSecret(): string
    {
        return (string)Config::get('medods', 'api_secret', '');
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
        return self::apiIdentity() !== '' && trim(self::apiSecret()) !== '' && self::apiBaseUrl() !== '';
    }

    public static function maskSecret(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === 'CHANGE_ME') {
            return t('medods.settings.secret_empty');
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
        if ($s === self::SCOPE_IDENTITY || $s === self::SCOPE_CLINICAL) {
            return $s;
        }
        return self::SCOPE_CRM;
    }

    public static function scopeRank(string $scope): int
    {
        $s = self::normalizeScope($scope);
        if ($s === self::SCOPE_CLINICAL) {
            return 2;
        }
        if ($s === self::SCOPE_IDENTITY) {
            return 1;
        }
        return 0;
    }

    /** @return array<string,mixed> */
    public static function agentSetup(): array
    {
        $missing = [];
        if (!self::isStub()) {
            if (self::apiIdentity() === '') {
                $missing[] = 'api_identity';
            }
            if (trim(self::apiSecret()) === '') {
                $missing[] = 'api_secret';
            }
            if (self::apiBaseUrl() === '') {
                $missing[] = 'api_base_url';
            }
        }
        if (!self::workerTokenConfigured()) {
            $missing[] = 'worker_token';
        }

        $next = [];
        if ($missing !== []) {
            $next[] = 'POST /medods/settings?format=json with missing fields (empty secret = keep previous)';
        }
        $next[] = 'POST /medods?format=json action=ping';
        $next[] = 'POST /medods/import?format=json action=refs&dry_run=1';
        $next[] = 'POST /medods/import?format=json action=clients&dry_run=1';
        if (self::appointmentSotIsFreesaas()) {
            $next[] = 'appointment_sot=freesaas — enable push_enabled=1 after soak and flush outbox';
        } else {
            $next[] = 'appointment_sot=medods — FreeSaaS mirrors; create visits in the MIS until cutover';
        }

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
            'ledger_ready' => self::ledgerReady(),
            'worker_token_configured' => self::workerTokenConfigured(),
            'clinic_id' => self::clinicId(),
            'missing' => $missing,
            'writable_fields' => array_keys(self::defaults()),
            'next_steps' => $next,
        ];
    }
}
