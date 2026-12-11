<?php
declare(strict_types=1);

final class NapopravkuConfig
{
    public const SECTION = 'napopravku';

    public static function mode(): string
    {
        $m = strtolower(trim((string)Config::get(self::SECTION, 'mode', 'stub')));
        return $m === 'live' ? 'live' : 'stub';
    }

    public static function apiBaseUrl(): string
    {
        $url = trim((string)Config::get(self::SECTION, 'api_base_url', 'https://rta-api.napopravku.ru'));
        return rtrim($url !== '' ? $url : 'https://rta-api.napopravku.ru', '/');
    }

    public static function apiToken(): string
    {
        return trim((string)Config::get(self::SECTION, 'api_token', ''));
    }

    public static function clinicExternalId(): string
    {
        return trim((string)Config::get(self::SECTION, 'clinic_external_id', ''));
    }

    public static function clinicName(): string
    {
        return trim((string)Config::get(self::SECTION, 'clinic_name', ''));
    }

    public static function horizonDays(): int
    {
        $days = (int)Config::get(self::SECTION, 'horizon_days', 30);
        return max(1, min(60, $days));
    }

    public static function slotStepMin(): int
    {
        $step = (int)Config::get(self::SECTION, 'slot_step_min', 30);
        return in_array($step, [5, 10, 15, 20, 30, 60], true) ? $step : 30;
    }

    public static function cronEnabled(): bool
    {
        return (int)Config::get(self::SECTION, 'cron_enabled', 0) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    public static function safeSnapshot(): array
    {
        return [
            'mode' => self::mode(),
            'api_base_url' => self::apiBaseUrl(),
            'has_api_token' => self::apiToken() !== '',
            'clinic_external_id' => self::clinicExternalId(),
            'clinic_name' => self::clinicName(),
            'horizon_days' => self::horizonDays(),
            'slot_step_min' => self::slotStepMin(),
            'cron_enabled' => self::cronEnabled(),
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    public static function saveFromInput(array $post): void
    {
        $mode = strtolower(trim((string)($post['mode'] ?? 'stub')));
        Config::set(self::SECTION, 'mode', $mode === 'live' ? 'live' : 'stub');

        $url = trim((string)($post['api_base_url'] ?? 'https://rta-api.napopravku.ru'));
        if ($url !== '' && preg_match('#^https?://#i', $url)) {
            Config::set(self::SECTION, 'api_base_url', rtrim($url, '/'));
        }

        if (array_key_exists('api_token', $post)) {
            $val = trim((string)$post['api_token']);
            if ($val !== '') {
                Config::set(self::SECTION, 'api_token', $val);
            }
        }

        Config::set(self::SECTION, 'clinic_external_id', trim((string)($post['clinic_external_id'] ?? '')));
        Config::set(self::SECTION, 'clinic_name', trim((string)($post['clinic_name'] ?? '')));

        $days = max(1, min(60, (int)($post['horizon_days'] ?? 30)));
        Config::set(self::SECTION, 'horizon_days', (string)$days);

        $step = (int)($post['slot_step_min'] ?? 30);
        if (!in_array($step, [5, 10, 15, 20, 30, 60], true)) {
            $step = 30;
        }
        Config::set(self::SECTION, 'slot_step_min', (string)$step);
        Config::set(self::SECTION, 'cron_enabled', !empty($post['cron_enabled']) ? '1' : '0');
    }
}
