<?php
declare(strict_types=1);

/** Ini-backed settings for terminals module ([terminals] in cfg/modules/terminals.ini). */
final class TerminalsConfig
{
    /** @return array<string, string|int> */
    public static function defaults(): array
    {
        return [
            'registry_enabled' => '1',
            'analytics_enabled' => '1',
            'sync_enabled' => '1',
            // Off → stub/debug data, no live 1C calls.
            '1c_enabled' => '1',
            '1c_url' => '',
            '1c_auth' => '',
            '1c_apikey' => '',
            '1c_terminal' => '',
            '1c_uid' => '',
            '1c_timeout_sec' => 30,
            'worker_token' => 'CHANGE_ME',
            'booking_terminal_id' => '',
            'booking_admin_id' => '',
            'lead_sec' => 180,
            'lead_sec_api' => 600,
            'slot_interval_min' => 15,
            'chill_product_id' => 16,
            // Floor may book past staff PRICE_COL end (still on roster + salon hours).
            'ignore_staff_shift_windows' => '1',
            // Visit IS_OASIS=1 only inside [start, end_excl) (Y-m-d).
            'oasis_window_start' => '2026-09-01',
            'oasis_window_end_excl' => '2027-01-01',
            // Purge map rows older than N days with no salon procedures (0 = off).
            'onec_map_purge_days' => 3,
        ];
    }

    /** @return array<string, string> */
    public static function formValues(): array
    {
        $out = [];
        foreach (self::defaults() as $key => $default) {
            if (in_array($key, ['registry_enabled', 'analytics_enabled', 'sync_enabled', '1c_enabled', 'ignore_staff_shift_windows'], true)) {
                $out[$key] = self::flag($key, (string)$default === '1') ? '1' : '0';
                continue;
            }
            if (in_array($key, ['1c_timeout_sec', 'lead_sec', 'lead_sec_api', 'slot_interval_min', 'chill_product_id', 'onec_map_purge_days'], true)) {
                $out[$key] = (string)self::int($key, (int)$default);
                continue;
            }
            if (in_array($key, ['1c_auth', '1c_apikey', 'worker_token'], true)) {
                $raw = (string)Config::get('terminals', $key, $default);
                $out[$key . '_masked'] = self::maskSecret($raw);
                $out[$key] = '';
                continue;
            }
            $out[$key] = (string)Config::get('terminals', $key, $default);
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $post
     */
    public static function saveFromPost(array $post): void
    {
        foreach (['registry_enabled', 'analytics_enabled', 'sync_enabled', '1c_enabled', 'ignore_staff_shift_windows', '1c_ssl_verify'] as $key) {
            Config::set('terminals', $key, !empty($post[$key]) ? '1' : '0');
        }

        $onecUrl = trim((string)($post['1c_url'] ?? ''));
        // 1C usually lives on the office LAN; the operator types this address on purpose,
        // so the public-IP rule is lifted for RFC1918/loopback targets only (see SafeHttp).
        if ($onecUrl !== '' && empty(SafeHttp::validateOutboundUrl($onecUrl, true, true)['ok'])) {
            throw new InvalidArgumentException(t('terminals.settings.err_1c_url'));
        }
        Config::set('terminals', '1c_url', $onecUrl);
        Config::set('terminals', '1c_terminal', trim((string)($post['1c_terminal'] ?? '')));
        Config::set('terminals', '1c_uid', trim((string)($post['1c_uid'] ?? '')));
        $timeout = max(5, min(120, (int)($post['1c_timeout_sec'] ?? 30)));
        Config::set('terminals', '1c_timeout_sec', (string)$timeout);

        Config::set('terminals', 'booking_terminal_id', trim((string)($post['booking_terminal_id'] ?? '')));
        Config::set('terminals', 'booking_admin_id', trim((string)($post['booking_admin_id'] ?? '')));
        Config::set('terminals', 'lead_sec', (string)max(0, min(7200, (int)($post['lead_sec'] ?? 180))));
        Config::set('terminals', 'lead_sec_api', (string)max(0, min(7200, (int)($post['lead_sec_api'] ?? 600))));
        self::saveSlotIntervalFromPost($post);
        Config::set('terminals', 'chill_product_id', (string)max(0, (int)($post['chill_product_id'] ?? 16)));
        Config::set(
            'terminals',
            'onec_map_purge_days',
            (string)max(0, min(90, (int)($post['onec_map_purge_days'] ?? 3)))
        );

        foreach (['1c_auth', '1c_apikey', 'worker_token'] as $secretKey) {
            $incoming = (string)($post[$secretKey] ?? '');
            if (trim($incoming) !== '') {
                Config::set('terminals', $secretKey, trim($incoming));
            }
        }
    }

    public static function flag(string $key, bool $default = true): bool
    {
        $raw = Config::get('terminals', $key, $default ? '1' : '0');
        if (is_bool($raw)) {
            return $raw;
        }
        $s = strtolower(trim((string)$raw));
        if ($s === '' || $s === '0' || $s === 'false' || $s === 'off' || $s === 'no') {
            return false;
        }
        return true;
    }

    public static function int(string $key, int $default): int
    {
        $raw = Config::get('terminals', $key, $default);
        return is_numeric($raw) ? (int)$raw : $default;
    }

    public static function string(string $key, string $default = ''): string
    {
        return (string)Config::get('terminals', $key, $default);
    }

    public static function registryEnabled(): bool
    {
        return self::flag('registry_enabled', true);
    }

    public static function analyticsEnabled(): bool
    {
        return self::flag('analytics_enabled', true);
    }

    public static function syncEnabled(): bool
    {
        return self::flag('sync_enabled', true);
    }

    public static function workerTokenConfigured(): bool
    {
        $t = trim(self::string('worker_token', 'CHANGE_ME'));
        return $t !== '' && $t !== 'CHANGE_ME';
    }

    /** Global toggle (legacy «Активирован модуль связи с 1С»). */
    public static function onecEnabled(): bool
    {
        return self::flag('1c_enabled', true);
    }

    /** Credentials present (independent of onecEnabled). */
    public static function onecReady(): bool
    {
        return trim(self::string('1c_url')) !== ''
            && trim(self::string('1c_auth')) !== ''
            && trim(self::string('1c_apikey')) !== ''
            && trim(self::string('1c_terminal')) !== '';
    }

    /** Live HTTP to 1C allowed: enabled + credentials. */
    public static function onecLive(): bool
    {
        return self::onecEnabled() && self::onecReady();
    }

    /**
     * Use stub/debug 1C responses (no network).
     * Only when globally off (1c_enabled=0) or explicit per-call disable.
     * Incomplete credentials while enabled must NOT stub — callers fail loudly.
     */
    public static function onecStubMode(bool $requestDisable = false): bool
    {
        return $requestDisable || !self::onecEnabled();
    }

    /** @return array{url:string,auth:string,apikey:string,terminal:string,uid:string,timeout:int,ssl_verify:bool} */
    public static function onec(): array
    {
        return [
            'url' => rtrim(trim(self::string('1c_url')), '/'),
            'auth' => trim(self::string('1c_auth')),
            'apikey' => trim(self::string('1c_apikey')),
            'terminal' => trim(self::string('1c_terminal')),
            'uid' => trim(self::string('1c_uid')),
            'timeout' => max(5, self::int('1c_timeout_sec', 30)),
            // Default on; only an operator deploying against a self-signed LAN 1C turns it off.
            'ssl_verify' => self::string('1c_ssl_verify') !== '0',
        ];
    }

    /** Floor /t lead (seconds) — global default. */
    public static function leadSec(): int
    {
        return max(0, min(7200, self::int('lead_sec', 180)));
    }

    /**
     * Effective /t lead for a terminal row.
     * Terminal LEAD_SEC > 0 overrides global; 0/missing → global.
     *
     * @param array<string,mixed>|null $terminal
     */
    public static function leadSecForTerminal(?array $terminal): int
    {
        $override = max(0, (int)($terminal['lead_sec'] ?? 0));
        if ($override > 0) {
            return min(7200, $override);
        }
        return self::leadSec();
    }

    /** Agent /terminals/floor API lead (seconds). */
    public static function leadSecApi(): int
    {
        return max(0, min(7200, self::int('lead_sec_api', 600)));
    }

    /**
     * Persist floor slot interval only (calendar settings embed).
     *
     * @param array<string,mixed> $post
     */
    public static function saveSlotIntervalFromPost(array $post): void
    {
        $raw = $post['slot_interval_min'] ?? 15;
        $n = class_exists(BookingSlots::class, false)
            ? BookingSlots::normalizeIntervalMinutes($raw, 15)
            : (in_array((int)$raw, [5, 10, 15, 20, 30], true) ? (int)$raw : 15);
        Config::set('terminals', 'slot_interval_min', (string)$n);
    }

    /** Floor /t slot grid (minutes). */
    public static function slotIntervalMin(): int
    {
        $raw = self::int('slot_interval_min', 15);
        return class_exists(BookingSlots::class, false)
            ? BookingSlots::normalizeIntervalMinutes($raw, 15)
            : (in_array($raw, [5, 10, 15, 20, 30], true) ? $raw : 15);
    }

    public static function slotIntervalSec(): int
    {
        return self::slotIntervalMin() * 60;
    }

    /**
     * Engine opts for floor availability + commit gate. Probes stay on the fine engine grid
     * so a start right after a busy block (e.g. 12:05 after a break) remains bookable;
     * slot_interval_min only thins the list (BookingSlots::filterListSlots).
     *
     * @return array{respect_staff_shift:bool}
     */
    public static function bookingSlotOpts(): array
    {
        return self::bookingShiftOpts();
    }

    public static function chillProductId(): int
    {
        return max(0, self::int('chill_product_id', 16));
    }

    /**
     * When true (default), /t and floor book ignore staff PRICE_COL end times
     * (still require roster day + salon work hours). Site/API/MCP never read this.
     */
    public static function ignoreStaffShiftWindows(): bool
    {
        return self::flag('ignore_staff_shift_windows', true);
    }

    /** @return array{respect_staff_shift:bool} */
    public static function bookingShiftOpts(): array
    {
        return ['respect_staff_shift' => !self::ignoreStaffShiftWindows()];
    }

    public static function maskSecret(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === 'CHANGE_ME') {
            return t('terminals.settings.secret_empty');
        }
        $len = mb_strlen($raw);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        return mb_substr($raw, 0, 2) . str_repeat('*', min(12, $len - 4)) . mb_substr($raw, -2);
    }

    public static function maskCode(string $code): string
    {
        $code = trim($code);
        if ($code === '') {
            return '';
        }
        $len = mb_strlen($code);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }
        return mb_substr($code, 0, 2) . str_repeat('*', max(4, $len - 4)) . mb_substr($code, -2);
    }
}
