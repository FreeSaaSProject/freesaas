<?php
declare(strict_types=1);

/**
 * Module settings (cfg/modules/budget.ini, section [budget]). Every read is normalised and then passed through
 * `budget.settings.resolve`, so an overlay module can return its own assumptions without editing this one.
 */
final class BudgetSettings
{
    private const SECTION = 'budget';

    private const CHOICES = [
        'analytics_window' => ['r12', 'year', 'all'],
        'plan_input' => ['both', 'pct', 'amount'],
        'week_split' => ['days', 'equal'],
        'month_basis' => ['calendar', 'weeks'],
        'type_rollup' => ['subtree', 'one_level'],
        'cost_plan_base' => ['target', 'fact_income'],
        'revenue_source' => ['operating', 'rev_articles'],
        'unallocated_row' => ['on', 'off'],
        'income_staff_detail' => ['by_service', 'total'],
        'income_goods_detail' => ['on', 'off'],
    ];

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'variant_shift_pct' => 15.0,
            'analytics_window' => 'r12',
            'tolerance_warn_pct' => 5.0,
            'tolerance_crit_pct' => 10.0,
            'tolerance_abs_floor' => 1.0,
            'plan_input' => 'both',
            'week_split' => 'days',
            'month_basis' => 'calendar',
            'type_rollup' => 'subtree',
            'cost_plan_base' => 'target',
            'revenue_source' => 'operating',
            'unallocated_row' => 'on',
            'be_exclude_kinds' => ['capex', 'own'],
            'be_target_profit' => 0.0,
            'income_metrics_off' => [],
            'income_staff_detail' => 'by_service',
            'income_goods_detail' => 'on',
        ];
    }

    /**
     * @param array<string,mixed> $context optional ym / branch_id / scope of the caller
     * @return mixed
     */
    public static function get(string $key, array $context = [])
    {
        $defaults = self::defaults();
        $default = $defaults[$key] ?? null;
        $raw = Config::get(self::SECTION, $key, null);
        $value = $raw === null ? $default : self::normalize($key, $raw);
        $payload = EventBus::emit('budget.settings.resolve', ['key' => $key, 'value' => $value, 'context' => $context]);
        if (is_array($payload) && array_key_exists('value', $payload)) {
            $value = self::normalize($key, $payload['value']);
        }
        return $value;
    }

    /** Percent the Pessimistic / Optimistic variants shift base revenue by. */
    public static function variantShiftPct(): float
    {
        return (float)self::get('variant_shift_pct');
    }

    public static function analyticsWindow(): string
    {
        return (string)self::get('analytics_window');
    }

    /** @return array<string,mixed> all keys, resolved */
    public static function values(): array
    {
        $out = [];
        foreach (array_keys(self::defaults()) as $key) {
            $out[$key] = self::get($key);
        }
        return $out;
    }

    /** @param array<string,mixed> $in */
    public static function save(array $in): void
    {
        $write = [];
        foreach (array_keys(self::defaults()) as $key) {
            if (!array_key_exists($key, $in)) {
                continue;
            }
            $write[$key] = self::validate($key, $in[$key]);
        }
        foreach ($write as $key => $str) {
            Config::set(self::SECTION, $key, $str);
        }
        if (class_exists('BudgetIncomeMetrics', false)) {
            BudgetIncomeMetrics::flush(); // the planned-metric set may have changed
        }
    }

    /** @return list<string> metric / line-family ids switched off in the income planning */
    public static function incomeMetricsOff(): array
    {
        $v = self::get('income_metrics_off');
        return is_array($v) ? array_values(array_map('strval', $v)) : [];
    }

    /** `by_service` (specialist × service lines) or `total` (one amount per specialist). */
    public static function incomeStaffDetail(): string
    {
        return (string)self::get('income_staff_detail');
    }

    /** `on` = service rows (`good:*`, `cat:*`) are planned, `off` = hidden. */
    public static function incomeGoodsDetail(): string
    {
        return (string)self::get('income_goods_detail');
    }

    /**
     * Strict check of a submitted value; returns the string stored in the ini.
     *
     * @param mixed $raw
     */
    private static function validate(string $key, $raw): string
    {
        if ($key === 'variant_shift_pct') {
            $v = self::num($raw);
            if ($v === null || $v <= 0 || $v >= 95) {
                throw new InvalidArgumentException(t('budget.settings.err.shift'));
            }
            return self::numStr($v);
        }
        if (isset(self::CHOICES[$key])) {
            $v = strtolower(trim((string)(is_scalar($raw) ? $raw : '')));
            if (!in_array($v, self::CHOICES[$key], true)) {
                throw new InvalidArgumentException($key === 'analytics_window'
                    ? t('budget.settings.err.window')
                    : t('budget.settings.err.value', ['key' => $key]));
            }
            return $v;
        }
        if ($key === 'be_exclude_kinds') {
            $kinds = self::kindList($raw);
            return implode(',', $kinds);
        }
        if ($key === 'income_metrics_off') {
            $ids = self::metricIdList($raw);
            if (class_exists('BudgetIncomeMetrics', false)) {
                $known = BudgetIncomeMetrics::knownIds();
                foreach ($ids as $id) {
                    if (!in_array($id, $known, true)) {
                        throw new InvalidArgumentException(t('budget.settings.err.metric', ['id' => $id]));
                    }
                }
            }
            return implode(',', $ids);
        }
        $v = self::num($raw);
        $ok = $v !== null && $v >= 0;
        if ($ok && ($key === 'tolerance_warn_pct' || $key === 'tolerance_crit_pct')) {
            $ok = $v < 100;
        }
        if (!$ok) {
            throw new InvalidArgumentException(t('budget.settings.err.value', ['key' => $key]));
        }
        return self::numStr((float)$v);
    }

    /**
     * Lenient normalisation for reading: an invalid value falls back to the default.
     *
     * @param mixed $raw
     * @return mixed
     */
    private static function normalize(string $key, $raw)
    {
        $defaults = self::defaults();
        if (!array_key_exists($key, $defaults)) {
            return $raw;
        }
        $default = $defaults[$key];
        if ($key === 'variant_shift_pct') {
            $v = self::num($raw);
            return $v !== null && $v > 0 && $v < 95 ? $v : $default;
        }
        if (isset(self::CHOICES[$key])) {
            $v = strtolower(trim((string)(is_scalar($raw) ? $raw : '')));
            return in_array($v, self::CHOICES[$key], true) ? $v : $default;
        }
        if ($key === 'be_exclude_kinds') {
            return self::kindList($raw);
        }
        if ($key === 'income_metrics_off') {
            return self::metricIdList($raw);
        }
        $v = self::num($raw);
        if ($v === null || $v < 0) {
            return $default;
        }
        if (($key === 'tolerance_warn_pct' || $key === 'tolerance_crit_pct') && $v >= 100) {
            return $default;
        }
        return $v;
    }

    /**
     * @param mixed $raw list or comma-separated string
     * @return list<string>
     */
    private static function kindList($raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string)(is_scalar($raw) ? $raw : ''));
        $known = BudgetArticlesRepository::kinds();
        $out = [];
        foreach ($items as $item) {
            $k = strtolower(trim((string)(is_scalar($item) ? $item : '')));
            if ($k !== '' && in_array($k, $known, true) && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        }
        return $out;
    }

    /**
     * Well-formed metric ids (`clients_new`) and line-family ids (`staff:*`) of a list or a comma-separated string.
     *
     * @param mixed $raw
     * @return list<string>
     */
    private static function metricIdList($raw): array
    {
        $items = is_array($raw) ? $raw : explode(',', (string)(is_scalar($raw) ? $raw : ''));
        $out = [];
        foreach ($items as $item) {
            $id = trim((string)(is_scalar($item) ? $item : ''));
            if ($id !== '' && strlen($id) <= 64 && preg_match('/^[A-Za-z0-9_]+(?::\*)?$/', $id) === 1 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** @param mixed $raw */
    private static function num($raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float)$raw;
        }
        if (!is_string($raw)) {
            return null;
        }
        $s = str_replace([',', ' '], ['.', ''], trim($raw));
        return is_numeric($s) ? (float)$s : null;
    }

    private static function numStr(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }
}
