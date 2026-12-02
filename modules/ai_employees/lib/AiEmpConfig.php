<?php
declare(strict_types=1);

/** Ini-backed settings for ai_employees (`cfg/modules/ai_employees.ini`). */
final class AiEmpConfig
{
    public const SECTION = 'ai_employees';

    public static function openrouterApiKey(): string
    {
        $key = trim((string)Config::get(self::SECTION, 'openrouter_api_key', ''));
        // Ini may keep quotes around the value.
        if ($key !== '' && (($key[0] === '"' && str_ends_with($key, '"')) || ($key[0] === "'" && str_ends_with($key, "'")))) {
            $key = trim(substr($key, 1, -1));
        }
        return $key;
    }

    public static function seriesBudgetMaxUsd(): float
    {
        return self::float('qa_series_budget_max_usd', 2.0);
    }

    public static function seriesBudgetDefaultUsd(): float
    {
        $d = self::float('qa_series_budget_default_usd', 2.0);
        $max = self::seriesBudgetMaxUsd();
        return min($d, $max);
    }

    public static function perCallReserveUsd(): float
    {
        return max(0.01, self::float('qa_per_call_reserve_usd', 0.25));
    }

    /**
     * Public/agent view — never returns the raw OpenRouter key.
     *
     * @return array<string,mixed>
     */
    public static function publicSettings(): array
    {
        $key = self::openrouterApiKey();
        $masked = '';
        if ($key !== '') {
            $masked = strlen($key) <= 12
                ? str_repeat('•', strlen($key))
                : substr($key, 0, 8) . str_repeat('•', max(4, strlen($key) - 12)) . substr($key, -4);
        }
        return [
            'openrouter_api_key_masked' => $masked,
            'has_openrouter_api_key' => $key !== '',
            'qa_series_budget_max_usd' => self::seriesBudgetMaxUsd(),
            'qa_series_budget_default_usd' => self::seriesBudgetDefaultUsd(),
            'qa_per_call_reserve_usd' => self::perCallReserveUsd(),
        ];
    }

    /**
     * @param array<string,mixed> $in
     */
    public static function saveFromInput(array $in): void
    {
        if (array_key_exists('openrouter_api_key', $in)) {
            $raw = trim((string)$in['openrouter_api_key']);
            // Keep existing when UI/agent echoes a masked value.
            if ($raw !== '' && !str_contains($raw, '•') && !str_contains($raw, '*')) {
                Config::set(self::SECTION, 'openrouter_api_key', $raw);
            }
        }
        foreach (['qa_series_budget_max_usd', 'qa_series_budget_default_usd', 'qa_per_call_reserve_usd'] as $k) {
            if (!array_key_exists($k, $in) || $in[$k] === '' || $in[$k] === null) {
                continue;
            }
            if (!is_numeric($in[$k])) {
                throw new InvalidArgumentException($k . '_invalid');
            }
            $v = (float)$in[$k];
            if ($v < 0) {
                throw new InvalidArgumentException($k . '_negative');
            }
            Config::set(self::SECTION, $k, (string)$v);
        }
    }

    private static function float(string $key, float $default): float
    {
        $raw = Config::get(self::SECTION, $key, (string)$default);
        if (!is_numeric($raw)) {
            return $default;
        }
        return (float)$raw;
    }
}
