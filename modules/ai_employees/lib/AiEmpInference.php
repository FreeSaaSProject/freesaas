<?php
declare(strict_types=1);

/**
 * Normalize inference overrides (employee defaults + QA session).
 * Keys never include secrets.
 */
final class AiEmpInference
{
    public const KEYS = [
        'provider',
        'model',
        'reasoning_effort',
        'temperature',
        'max_output_tokens',
        'max_tool_iterations',
        'openrouter_provider',
        'allow_fallback',
        'api_base',
    ];

    /**
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function normalize(array $raw): array
    {
        $out = [];
        if (isset($raw['provider']) || isset($raw['model'])) {
            $p = AiEmpSupport::str((string)($raw['provider'] ?? ''), 64);
            $m = AiEmpSupport::str((string)($raw['model'] ?? ''), 128);
            if ($p !== '') {
                $out['provider'] = $p;
            }
            if ($m !== '') {
                $out['model'] = $m;
            }
        }
        if (array_key_exists('reasoning_effort', $raw) && $raw['reasoning_effort'] !== null && $raw['reasoning_effort'] !== '') {
            $out['reasoning_effort'] = AiEmpSupport::str((string)$raw['reasoning_effort'], 32);
        }
        if (array_key_exists('temperature', $raw) && $raw['temperature'] !== null && $raw['temperature'] !== '') {
            $t = (float)$raw['temperature'];
            if ($t >= 0 && $t <= 2) {
                $out['temperature'] = $t;
            }
        }
        if (array_key_exists('max_output_tokens', $raw) && (int)$raw['max_output_tokens'] > 0) {
            $out['max_output_tokens'] = min(200000, max(1, (int)$raw['max_output_tokens']));
        }
        if (array_key_exists('max_tool_iterations', $raw) && (int)$raw['max_tool_iterations'] > 0) {
            $out['max_tool_iterations'] = min(200, max(1, (int)$raw['max_tool_iterations']));
        }
        if (array_key_exists('openrouter_provider', $raw) && (string)$raw['openrouter_provider'] !== '') {
            $out['openrouter_provider'] = AiEmpSupport::str((string)$raw['openrouter_provider'], 128);
        }
        if (array_key_exists('allow_fallback', $raw)) {
            $out['allow_fallback'] = AiEmpSupport::bool($raw['allow_fallback']);
        }
        if (array_key_exists('api_base', $raw) && (string)$raw['api_base'] !== '') {
            $base = AiEmpSupport::str((string)$raw['api_base'], 512);
            // No secrets in URL query; strip obvious credential patterns.
            if ($base !== '' && !preg_match('/(api[_-]?key|token|secret)=/i', $base)) {
                $out['api_base'] = $base;
            }
        }
        return $out;
    }

    /**
     * Employee defaults from INFERENCE_JSON.
     *
     * @param array<string,mixed> $emp
     * @return array<string,mixed>
     */
    public static function fromEmployee(array $emp): array
    {
        return self::normalize(AiEmpSupport::decode((string)($emp['INFERENCE_JSON'] ?? '')));
    }

    /**
     * Merge employee defaults with session overrides (session wins).
     *
     * @param array<string,mixed> $defaults
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
     */
    public static function merge(array $defaults, array $overrides): array
    {
        $a = self::normalize($defaults);
        $b = self::normalize($overrides);
        return array_merge($a, $b);
    }

    /**
     * Extract inference fields from a POST/JSON body (create/set).
     *
     * @param array<string,mixed> $in
     * @return array<string,mixed>
     */
    public static function fromInput(array $in): array
    {
        $raw = [];
        if (is_array($in['inference'] ?? null)) {
            $raw = $in['inference'];
        }
        foreach (self::KEYS as $k) {
            if (array_key_exists($k, $in)) {
                $raw[$k] = $in[$k];
            }
        }
        return self::normalize($raw);
    }
}
