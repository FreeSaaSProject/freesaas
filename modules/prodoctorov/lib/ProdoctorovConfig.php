<?php
declare(strict_types=1);

final class ProdoctorovConfig
{
    public const SECTION = 'prodoctorov';

    public static function mode(): string
    {
        $m = strtolower(trim((string)Config::get(self::SECTION, 'mode', 'stub')));
        return $m === 'live' ? 'live' : 'stub';
    }

    public static function apiBaseUrl(): string
    {
        $url = trim((string)Config::get(self::SECTION, 'api_base_url', 'https://api.medflex.ru'));
        return rtrim($url !== '' ? $url : 'https://api.medflex.ru', '/');
    }

    public static function misToken(): string
    {
        return trim((string)Config::get(self::SECTION, 'mis_token', ''));
    }

    public static function clinicToken(): string
    {
        return trim((string)Config::get(self::SECTION, 'clinic_token', ''));
    }

    public static function webhookSecret(): string
    {
        return trim((string)Config::get(self::SECTION, 'webhook_secret', ''));
    }

    public static function clinicExternalId(): string
    {
        return trim((string)Config::get(self::SECTION, 'clinic_external_id', ''));
    }

    public static function clinicProfileUrl(): string
    {
        return trim((string)Config::get(self::SECTION, 'clinic_profile_url', ''));
    }

    public static function clinicWidgetHtml(): string
    {
        return (string)Config::get(self::SECTION, 'clinic_widget_html', '');
    }

    public static function horizonDays(): int
    {
        $days = (int)Config::get(self::SECTION, 'horizon_days', 14);
        return max(1, min(60, $days));
    }

    public static function slotStepMin(): int
    {
        $step = (int)Config::get(self::SECTION, 'slot_step_min', 15);
        return in_array($step, [5, 10, 15, 20, 30, 60], true) ? $step : 15;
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
            'has_mis_token' => self::misToken() !== '',
            'has_clinic_token' => self::clinicToken() !== '',
            'has_webhook_secret' => self::webhookSecret() !== '',
            'clinic_external_id' => self::clinicExternalId(),
            'clinic_profile_url' => self::clinicProfileUrl(),
            'has_clinic_widget_html' => trim(self::clinicWidgetHtml()) !== '',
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

        $url = trim((string)($post['api_base_url'] ?? 'https://api.medflex.ru'));
        if ($url !== '' && preg_match('#^https?://#i', $url)) {
            Config::set(self::SECTION, 'api_base_url', rtrim($url, '/'));
        }

        foreach (['mis_token', 'clinic_token', 'webhook_secret'] as $secretKey) {
            if (array_key_exists($secretKey, $post)) {
                $val = trim((string)$post[$secretKey]);
                if ($val !== '') {
                    Config::set(self::SECTION, $secretKey, $val);
                }
            }
        }

        Config::set(self::SECTION, 'clinic_external_id', trim((string)($post['clinic_external_id'] ?? '')));

        $profileUrl = trim((string)($post['clinic_profile_url'] ?? ''));
        if ($profileUrl === '' || preg_match('#^https?://#i', $profileUrl)) {
            Config::set(self::SECTION, 'clinic_profile_url', $profileUrl);
        }

        Config::set(self::SECTION, 'clinic_widget_html', trim((string)($post['clinic_widget_html'] ?? '')));

        $days = max(1, min(60, (int)($post['horizon_days'] ?? 14)));
        Config::set(self::SECTION, 'horizon_days', (string)$days);

        $step = (int)($post['slot_step_min'] ?? 15);
        if (!in_array($step, [5, 10, 15, 20, 30, 60], true)) {
            $step = 15;
        }
        Config::set(self::SECTION, 'slot_step_min', (string)$step);
        Config::set(self::SECTION, 'cron_enabled', !empty($post['cron_enabled']) ? '1' : '0');
    }
}
