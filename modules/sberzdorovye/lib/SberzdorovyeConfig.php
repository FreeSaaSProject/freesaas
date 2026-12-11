<?php
declare(strict_types=1);

final class SberzdorovyeConfig
{
    public const SECTION = 'sberzdorovye';

    public static function mode(): string
    {
        $m = strtolower(trim((string)Config::get(self::SECTION, 'mode', 'stub')));
        return $m === 'live' ? 'live' : 'stub';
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
        $days = (int)Config::get(self::SECTION, 'horizon_days', 14);
        return max(1, min(60, $days));
    }

    public static function slotStepMin(): int
    {
        $step = (int)Config::get(self::SECTION, 'slot_step_min', 30);
        return in_array($step, [5, 10, 15, 20, 30, 60], true) ? $step : 30;
    }

    /**
     * @return array<string, mixed>
     */
    public static function safeSnapshot(): array
    {
        return [
            'mode' => self::mode(),
            'has_api_token' => self::apiToken() !== '',
            'clinic_external_id' => self::clinicExternalId(),
            'clinic_name' => self::clinicName(),
            'horizon_days' => self::horizonDays(),
            'slot_step_min' => self::slotStepMin(),
        ];
    }

    /**
     * @param array<string, mixed> $post
     */
    public static function saveFromInput(array $post): void
    {
        $mode = strtolower(trim((string)($post['mode'] ?? 'stub')));
        Config::set(self::SECTION, 'mode', $mode === 'live' ? 'live' : 'stub');

        if (array_key_exists('api_token', $post)) {
            $val = trim((string)$post['api_token']);
            if ($val !== '') {
                Config::set(self::SECTION, 'api_token', $val);
            }
        }

        Config::set(self::SECTION, 'clinic_external_id', trim((string)($post['clinic_external_id'] ?? '')));
        Config::set(self::SECTION, 'clinic_name', trim((string)($post['clinic_name'] ?? '')));

        $days = max(1, min(60, (int)($post['horizon_days'] ?? 14)));
        Config::set(self::SECTION, 'horizon_days', (string)$days);

        $step = (int)($post['slot_step_min'] ?? 30);
        if (!in_array($step, [5, 10, 15, 20, 30, 60], true)) {
            $step = 30;
        }
        Config::set(self::SECTION, 'slot_step_min', (string)$step);
    }
}
