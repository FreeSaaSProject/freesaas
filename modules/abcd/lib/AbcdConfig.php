<?php
declare(strict_types=1);

/**
 * Thresholds in cfg/modules/abcd.ini ([abcd] section).
 */
final class AbcdConfig
{
    public const SECTION = 'abcd';
    public const MEDIAN = 'median';

    public static function liquidityThresholdRaw(): string
    {
        return trim((string)Config::get(self::SECTION, 'liquidity_threshold', self::MEDIAN));
    }

    public static function marginThresholdRaw(): string
    {
        return trim((string)Config::get(self::SECTION, 'margin_threshold', self::MEDIAN));
    }

    /** @return array{liquidity_threshold:string,margin_threshold:string} */
    public static function formValues(): array
    {
        return [
            'liquidity_threshold' => self::liquidityThresholdRaw() !== '' ? self::liquidityThresholdRaw() : self::MEDIAN,
            'margin_threshold' => self::marginThresholdRaw() !== '' ? self::marginThresholdRaw() : self::MEDIAN,
        ];
    }

    /**
     * @param array<string,mixed> $post
     * @throws InvalidArgumentException
     */
    public static function saveFromPost(array $post): void
    {
        $write = [];
        foreach (['liquidity_threshold', 'margin_threshold'] as $key) {
            if (!array_key_exists($key, $post)) {
                continue;
            }
            $write[$key] = self::normalizeThreshold((string)$post[$key]);
        }
        foreach ($write as $k => $v) {
            Config::set(self::SECTION, $k, $v);
        }
    }

    /** @throws InvalidArgumentException */
    public static function normalizeThreshold(string $raw): string
    {
        $raw = strtolower(trim($raw));
        if ($raw === '' || $raw === self::MEDIAN) {
            return self::MEDIAN;
        }
        $raw = str_replace(',', '.', $raw);
        if (!is_numeric($raw)) {
            throw new InvalidArgumentException(t('abcd.settings.err.threshold'));
        }
        $v = (float)$raw;
        if ($v < 0.0 || $v > 1.0) {
            throw new InvalidArgumentException(t('abcd.settings.err.threshold'));
        }
        return rtrim(rtrim(sprintf('%.6f', $v), '0'), '.') ?: '0';
    }

    /**
     * Resolve a configured threshold against a list of sample values (0..1).
     *
     * @param list<float> $samples
     */
    public static function resolveCutoff(string $raw, array $samples): float
    {
        $raw = strtolower(trim($raw));
        if ($raw !== '' && $raw !== self::MEDIAN && is_numeric(str_replace(',', '.', $raw))) {
            $v = (float)str_replace(',', '.', $raw);
            return max(0.0, min(1.0, $v));
        }
        return self::median($samples);
    }

    /** @param list<float> $samples */
    public static function median(array $samples): float
    {
        $samples = array_values(array_filter($samples, static fn($v): bool => is_float($v) || is_int($v)));
        $n = count($samples);
        if ($n === 0) {
            return 0.0;
        }
        sort($samples, SORT_NUMERIC);
        $mid = intdiv($n, 2);
        if ($n % 2 === 1) {
            return (float)$samples[$mid];
        }
        return ((float)$samples[$mid - 1] + (float)$samples[$mid]) / 2.0;
    }
}
