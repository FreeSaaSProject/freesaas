<?php
declare(strict_types=1);

/** Ini-backed settings for infodent ([infodent] in cfg/modules/infodent.ini). */
final class InfodentConfig
{
    public const SOT_INFODENT = 'infodent';
    public const SOT_FREESAAS = 'freesaas';
    public const TRANSPORT_STUB = 'stub';
    public const TRANSPORT_LIVE = 'live';
    public const SOURCE = 'infodent';

    /** @return array<string, string|int> */
    public static function defaults(): array
    {
        return [
            'pull_enabled' => '1',
            'push_enabled' => '0',
            'appointment_sot' => self::SOT_INFODENT,
            'default_operator_id' => 0,
            'transport' => self::TRANSPORT_STUB,
            'clinic_host' => 'demo.infoclinica.ru',
            'api_xml_url' => 'https://api.infoclinica.ru/api/xml',
            'api_bi_url' => 'https://api.infoclinica.ru/api/dbproxy',
            'cert_path' => '',
            'cert_key_path' => '',
            'cert_key_pass' => '',
            'timeout_sec' => 30,
            'bi_enabled' => '0',
            'keep_identity' => '0',
            'keep_clinical' => '0',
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
            if (in_array($key, ['pull_enabled', 'push_enabled', 'bi_enabled', 'keep_identity', 'keep_clinical'], true)) {
                $out[$key] = self::flag($key, $key === 'pull_enabled') ? '1' : '0';
                continue;
            }
            if ($key === 'appointment_sot') {
                $out[$key] = self::appointmentSot();
                continue;
            }
            if ($key === 'transport') {
                $out[$key] = self::transport();
                continue;
            }
            if (in_array($key, [
                'timeout_sec', 'default_operator_id',
                'ledger_account_id', 'ledger_type_id', 'ledger_refund_type_id',
            ], true)) {
                $out[$key] = (string)self::int($key, (int)$default);
                continue;
            }
            if (in_array($key, ['cert_key_pass', 'worker_token'], true)) {
                $raw = (string)Config::get('infodent', $key, $default);
                $out[$key . '_masked'] = self::maskSecret($raw);
                $out[$key] = '';
                continue;
            }
            $out[$key] = (string)Config::get('infodent', $key, $default);
        }
        return $out;
    }

    /** @param array<string,mixed> $post */
    public static function saveFromPost(array $post): void
    {
        if (array_key_exists('pull_enabled', $post)) {
            Config::set('infodent', 'pull_enabled', !empty($post['pull_enabled']) ? '1' : '0');
        }
        if (array_key_exists('push_enabled', $post)) {
            Config::set('infodent', 'push_enabled', !empty($post['push_enabled']) ? '1' : '0');
        }
        if (array_key_exists('bi_enabled', $post)) {
            Config::set('infodent', 'bi_enabled', !empty($post['bi_enabled']) ? '1' : '0');
        }
        if (array_key_exists('keep_identity', $post)) {
            Config::set('infodent', 'keep_identity', !empty($post['keep_identity']) ? '1' : '0');
        }
        if (array_key_exists('keep_clinical', $post)) {
            Config::set('infodent', 'keep_clinical', !empty($post['keep_clinical']) ? '1' : '0');
        }
        if (array_key_exists('appointment_sot', $post)) {
            $sot = strtolower(trim((string)$post['appointment_sot']));
            Config::set('infodent', 'appointment_sot', $sot === self::SOT_FREESAAS ? self::SOT_FREESAAS : self::SOT_INFODENT);
        }
        if (array_key_exists('transport', $post)) {
            $t = strtolower(trim((string)$post['transport']));
            Config::set('infodent', 'transport', $t === self::TRANSPORT_LIVE ? self::TRANSPORT_LIVE : self::TRANSPORT_STUB);
        }
        if (array_key_exists('default_operator_id', $post)) {
            Config::set('infodent', 'default_operator_id', (string)max(0, (int)$post['default_operator_id']));
        }
        foreach (['clinic_host', 'api_xml_url', 'api_bi_url', 'cert_path', 'cert_key_path'] as $key) {
            if (array_key_exists($key, $post)) {
                Config::set('infodent', $key, trim((string)$post[$key]));
            }
        }
        if (array_key_exists('timeout_sec', $post)) {
            Config::set('infodent', 'timeout_sec', (string)max(5, min(120, (int)$post['timeout_sec'])));
        }
        foreach (['ledger_account_id', 'ledger_type_id', 'ledger_refund_type_id'] as $key) {
            if (array_key_exists($key, $post)) {
                Config::set('infodent', $key, (string)max(0, (int)$post[$key]));
            }
        }
        foreach (['cert_key_pass', 'worker_token'] as $secretKey) {
            $incoming = trim((string)($post[$secretKey] ?? ''));
            if ($incoming !== '') {
                Config::set('infodent', $secretKey, $incoming);
            }
        }
    }

    public static function flag(string $key, bool $default = true): bool
    {
        $raw = Config::get('infodent', $key, $default ? '1' : '0');
        if (is_bool($raw)) {
            return $raw;
        }
        $s = strtolower(trim((string)$raw));
        return !($s === '' || $s === '0' || $s === 'false' || $s === 'off' || $s === 'no');
    }

    public static function int(string $key, int $default): int
    {
        $raw = Config::get('infodent', $key, $default);
        return is_numeric($raw) ? (int)$raw : $default;
    }

    public static function string(string $key, string $default = ''): string
    {
        return (string)Config::get('infodent', $key, $default);
    }

    public static function pullEnabled(): bool
    {
        return self::flag('pull_enabled', true);
    }

    public static function pushEnabled(): bool
    {
        return self::flag('push_enabled', false);
    }

    public static function biEnabled(): bool
    {
        return self::flag('bi_enabled', false);
    }

    /** Passport, SNILS, addresses, workplace — off during dual-run. */
    public static function keepIdentity(): bool
    {
        return self::flag('keep_identity', false);
    }

    /** Diagnoses and HTML visit protocols — off during dual-run. */
    public static function keepClinical(): bool
    {
        return self::flag('keep_clinical', false);
    }

    public static function appointmentSot(): string
    {
        $sot = strtolower(trim(self::string('appointment_sot', self::SOT_INFODENT)));
        return $sot === self::SOT_FREESAAS ? self::SOT_FREESAAS : self::SOT_INFODENT;
    }

    public static function appointmentSotIsFreesaas(): bool
    {
        return self::appointmentSot() === self::SOT_FREESAAS;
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

    public static function clinicHost(): string
    {
        $h = strtolower(trim(self::string('clinic_host', (string)self::defaults()['clinic_host'])));
        $h = preg_replace('#^https?://#', '', $h) ?? $h;
        return rtrim($h, '/');
    }

    public static function tenant(): string
    {
        $h = self::clinicHost();
        return $h !== '' ? $h : 'stub';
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
        $cert = trim(self::string('cert_path'));
        return self::clinicHost() !== '' && $cert !== '' && is_readable($cert);
    }

    public static function maskSecret(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === 'CHANGE_ME') {
            return t('infodent.settings.secret_empty');
        }
        $len = mb_strlen($raw);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        return mb_substr($raw, 0, 2) . str_repeat('*', min(12, $len - 4)) . mb_substr($raw, -2);
    }

    /** @return array<string,mixed> */
    public static function agentSetup(): array
    {
        $missing = [];
        if (!self::isStub()) {
            if (self::clinicHost() === '') {
                $missing[] = 'clinic_host';
            }
            if (trim(self::string('cert_path')) === '') {
                $missing[] = 'cert_path';
            }
        }
        if (!self::workerTokenConfigured()) {
            $missing[] = 'worker_token';
        }

        $next = [];
        if ($missing !== []) {
            $next[] = 'POST /infodent/settings?format=json with missing fields (empty secret = keep previous)';
        }
        $next[] = 'POST /infodent?format=json action=ping';
        $next[] = 'POST /infodent/import?format=json action=refs&dry_run=1';
        $next[] = 'POST /infodent/import?format=json action=clients&dry_run=1';
        if (self::appointmentSotIsFreesaas()) {
            $next[] = 'appointment_sot=freesaas — enable push_enabled=1 after soak and flush outbox';
        } else {
            $next[] = 'appointment_sot=infodent — FreeSaaS mirrors; create visits in the MIS until cutover';
        }

        return [
            'pull_enabled' => self::pullEnabled(),
            'push_enabled' => self::pushEnabled(),
            'appointment_sot' => self::appointmentSot(),
            'transport' => self::transport(),
            'clinic_host' => self::clinicHost(),
            'api_ready' => self::apiReady(),
            'bi_enabled' => self::biEnabled(),
            'keep_identity' => self::keepIdentity(),
            'keep_clinical' => self::keepClinical(),
            'ledger_ready' => self::ledgerReady(),
            'worker_token_configured' => self::workerTokenConfigured(),
            'missing' => $missing,
            'writable_fields' => array_keys(self::defaults()),
            'next_steps' => $next,
        ];
    }
}
