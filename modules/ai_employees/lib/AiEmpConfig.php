<?php
declare(strict_types=1);

/** Ini-backed settings for ai_employees (`cfg/modules/ai_employees.ini`). */
final class AiEmpConfig
{
    public const SECTION = 'ai_employees';

    public static function openrouterApiKey(): string
    {
        return self::secret('openrouter_api_key');
    }

    public static function openaiApiKey(): string
    {
        return self::secret('openai_api_key');
    }

    public static function anthropicApiKey(): string
    {
        return self::secret('anthropic_api_key');
    }

    public static function llmBaseUrl(): string
    {
        return self::secret('llm_base_url');
    }

    /**
     * Non-empty LLM env vars to push into an edge employee's HERMES_HOME/.env.
     *
     * @return array<string,string>
     */
    public static function runtimeLlmEnv(): array
    {
        $env = [];
        $map = [
            'OPENROUTER_API_KEY' => self::openrouterApiKey(),
            'OPENAI_API_KEY' => self::openaiApiKey(),
            'ANTHROPIC_API_KEY' => self::anthropicApiKey(),
            'OPENAI_BASE_URL' => self::llmBaseUrl(),
        ];
        foreach ($map as $k => $v) {
            if ($v !== '') {
                $env[$k] = $v;
            }
        }
        return $env;
    }

    private static function secret(string $iniKey): string
    {
        $key = trim((string)Config::get(self::SECTION, $iniKey, ''));
        // Ini may keep quotes around the value.
        if ($key !== '' && (($key[0] === '"' && str_ends_with($key, '"')) || ($key[0] === "'" && str_ends_with($key, "'")))) {
            $key = trim(substr($key, 1, -1));
        }
        return $key;
    }

    private static function maskSecret(string $key): string
    {
        if ($key === '') {
            return '';
        }
        return strlen($key) <= 12
            ? str_repeat('•', strlen($key))
            : substr($key, 0, 8) . str_repeat('•', max(4, strlen($key) - 12)) . substr($key, -4);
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
        $or = self::openrouterApiKey();
        $oa = self::openaiApiKey();
        $an = self::anthropicApiKey();
        $bu = self::llmBaseUrl();
        return [
            'openrouter_api_key_masked' => self::maskSecret($or),
            'has_openrouter_api_key' => $or !== '',
            'openai_api_key_masked' => self::maskSecret($oa),
            'has_openai_api_key' => $oa !== '',
            'anthropic_api_key_masked' => self::maskSecret($an),
            'has_anthropic_api_key' => $an !== '',
            'llm_base_url' => $bu,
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
        foreach (['openrouter_api_key', 'openai_api_key', 'anthropic_api_key'] as $sk) {
            if (!array_key_exists($sk, $in)) {
                continue;
            }
            $raw = trim((string)$in[$sk]);
            // Keep existing when UI/agent echoes a masked value.
            if ($raw !== '' && !str_contains($raw, '•') && !str_contains($raw, '*')) {
                Config::set(self::SECTION, $sk, $raw);
            }
        }
        if (array_key_exists('llm_base_url', $in)) {
            $raw = trim((string)$in['llm_base_url']);
            if ($raw === '' || preg_match('#^https?://#i', $raw) === 1) {
                Config::set(self::SECTION, 'llm_base_url', $raw);
            } else {
                throw new InvalidArgumentException('llm_base_url_invalid');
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
