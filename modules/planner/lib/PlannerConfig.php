<?php
declare(strict_types=1);

/** Settings of cfg/modules/planner.ini, section [planner]. */
final class PlannerConfig
{
    public const SECTION = 'planner';

    /** @return array{limit_pct:float,load_cap_pct:float,hours_per_shift:float,profile:string} */
    public static function values(): array
    {
        $profile = strtolower(trim((string)Config::get(self::SECTION, 'profile', 'services')));
        if (!in_array($profile, ['services', 'generic'], true)) {
            $profile = 'services';
        }
        return [
            'limit_pct' => self::num('limit_pct', 30.0, 5.0, 90.0),
            'load_cap_pct' => self::num('load_cap_pct', 90.0, 10.0, 100.0),
            'hours_per_shift' => self::num('hours_per_shift', 8.0, 1.0, 24.0),
            'profile' => $profile,
        ];
    }

    /** @param array<string,mixed> $in */
    public static function save(array $in): void
    {
        $cur = self::values();
        if (array_key_exists('limit_pct', $in)) {
            $cur['limit_pct'] = self::clamp((float)str_replace(',', '.', (string)$in['limit_pct']), 5.0, 90.0);
        }
        if (array_key_exists('load_cap_pct', $in)) {
            $cur['load_cap_pct'] = self::clamp((float)str_replace(',', '.', (string)$in['load_cap_pct']), 10.0, 100.0);
        }
        if (array_key_exists('hours_per_shift', $in)) {
            $cur['hours_per_shift'] = self::clamp((float)str_replace(',', '.', (string)$in['hours_per_shift']), 1.0, 24.0);
        }
        if (array_key_exists('profile', $in)) {
            $p = strtolower(trim((string)$in['profile']));
            if (in_array($p, ['services', 'generic'], true)) {
                $cur['profile'] = $p;
            }
        }
        foreach ($cur as $k => $v) {
            Config::set(self::SECTION, $k, is_float($v) ? rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') : (string)$v);
        }
    }

    private static function num(string $key, float $default, float $min, float $max): float
    {
        $raw = Config::get(self::SECTION, $key, null);
        if ($raw === null || $raw === '') {
            return $default;
        }
        return self::clamp((float)str_replace(',', '.', (string)$raw), $min, $max);
    }

    private static function clamp(float $v, float $min, float $max): float
    {
        return max($min, min($max, $v));
    }
}
