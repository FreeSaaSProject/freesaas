<?php
declare(strict_types=1);

/**
 * Allowlisted params for KPI report families (run + share constraints).
 * Core period keys are always present; entity filters are open id_* (+ optional extras).
 */
final class ReportParams
{
    public const TTL_KINDS = ['1h', '1d', '1mo', '3mo', '1y'];

    /** TTL kinds allowed for guest shares (no year-long guest links). */
    public const TTL_KINDS_GUEST = ['1h', '1d', '1mo', '3mo'];

    public const AUDIENCES = ['guest', 'staff'];

    /** Built-in id_* always accepted (legacy + share merge). */
    public const KNOWN_ID_PARAMS = [
        'id_operator', 'id_admin', 'id_good',
        'id_branch', 'id_account', 'id_source', 'id_result', 'id_poll',
    ];

    /**
     * @param array<string,mixed> $raw
     * @param list<string> $extraParams additional param names from recipe controls (non-id ints/strings)
     * @return array<string,mixed>
     */
    public static function normalize(array $raw, array $extraParams = []): array
    {
        $year = (int)($raw['year'] ?? date('Y'));
        if ($year < 2000 || $year > 2100) {
            $year = (int)date('Y');
        }
        $month = (int)($raw['month'] ?? date('n'));
        if ($month < 1 || $month > 12) {
            $month = (int)date('n');
        }
        $grain = strtolower(trim((string)($raw['grain'] ?? 'month')));
        if ($grain !== 'year') {
            $grain = 'month';
        }
        $variant = strtolower(trim((string)($raw['variant'] ?? '')));
        if ($variant !== '' && !in_array($variant, ['ppa', 'full'], true)) {
            $variant = 'full';
        }
        if ($variant === '') {
            $variant = 'full';
        }

        $out = [
            'year' => $year,
            'month' => $month,
            'grain' => $grain,
            'dayshow' => !empty($raw['dayshow']) ? 1 : 0,
            'variant' => $variant,
        ];

        foreach (self::KNOWN_ID_PARAMS as $k) {
            $out[$k] = max(0, (int)($raw[$k] ?? 0));
        }

        // Open convention: any id_[a-z0-9_]+ from the request.
        foreach ($raw as $k => $v) {
            $k = (string)$k;
            if (isset($out[$k])) {
                continue;
            }
            if (preg_match('/^id_[a-z][a-z0-9_]*$/', $k)) {
                $out[$k] = max(0, (int)$v);
            }
        }

        foreach ($extraParams as $name) {
            $name = strtolower(trim((string)$name));
            if ($name === '' || isset($out[$name])) {
                continue;
            }
            if (!preg_match('/^[a-z][a-z0-9_]*$/', $name)) {
                continue;
            }
            if (preg_match('/^id_/', $name)) {
                $out[$name] = max(0, (int)($raw[$name] ?? 0));
            } else {
                $out[$name] = self::sanitizeScalar($raw[$name] ?? '');
            }
        }

        return $out;
    }

    /**
     * Normalize using a family's controls (extra non-id params).
     *
     * @param array<string,mixed> $raw
     * @return array<string,mixed>
     */
    public static function normalizeForFamily(string $familyId, array $raw): array
    {
        $extra = [];
        if (class_exists('BiControls', false) && $familyId !== '') {
            foreach (BiControls::forFamily($familyId) as $c) {
                $param = (string)($c['param'] ?? '');
                if ($param !== '' && ($c['type'] ?? '') !== 'period') {
                    $extra[] = $param;
                }
            }
        }
        return self::normalize($raw, $extra);
    }

    /**
     * Merge request params with share constraints (share wins on fixed keys).
     *
     * @param array<string,mixed> $request
     * @param array<string,mixed> $constraints from share PARAMS_JSON
     * @return array<string,mixed>
     */
    public static function mergeWithConstraints(array $request, array $constraints, string $familyId = ''): array
    {
        $base = $familyId !== ''
            ? self::normalizeForFamily($familyId, $request)
            : self::normalize($request);
        $out = $base;
        // Period always from request (whole-family live access).
        foreach ($constraints as $k => $v) {
            $k = (string)$k;
            if ($k === 'variant') {
                $vv = strtolower(trim((string)$v));
                if (in_array($vv, ['ppa', 'full'], true)) {
                    $out['variant'] = $vv;
                }
                continue;
            }
            if (preg_match('/^id_[a-z][a-z0-9_]*$/', $k) && (int)$v > 0) {
                $out[$k] = (int)$v;
            }
        }
        return $out;
    }

    /**
     * @return array{start:int,end:int,label:string}
     */
    public static function monthBounds(int $year, int $month): array
    {
        $start = (int)mktime(0, 0, 0, $month, 1, $year);
        $end = (int)mktime(23, 59, 59, $month, (int)date('t', $start), $year);
        return [
            'start' => $start,
            'end' => $end,
            'label' => sprintf('%04d-%02d', $year, $month),
        ];
    }

    /**
     * @return array{start:int,end:int,label:string}
     */
    public static function yearBounds(int $year): array
    {
        $start = (int)mktime(0, 0, 0, 1, 1, $year);
        $end = (int)mktime(23, 59, 59, 12, 31, $year);
        return [
            'start' => $start,
            'end' => $end,
            'label' => sprintf('%04d', $year),
        ];
    }

    /**
     * Period bounds from normalized run params (`grain` = month|year).
     *
     * @param array<string,mixed> $params
     * @return array{start:int,end:int,label:string}
     */
    public static function periodBounds(array $params): array
    {
        $year = (int)($params['year'] ?? date('Y'));
        if (($params['grain'] ?? 'month') === 'year') {
            return self::yearBounds($year);
        }
        $month = (int)($params['month'] ?? date('n'));
        return self::monthBounds($year, $month);
    }

    /**
     * Shift run params for compare queries.
     * - prev: previous month (or previous year when grain=year)
     * - prev_year: same month/grain one calendar year earlier
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public static function shiftParams(array $params, string $shift): array
    {
        $out = $params;
        $year = (int)($params['year'] ?? date('Y'));
        $month = (int)($params['month'] ?? date('n'));
        $grain = (string)($params['grain'] ?? 'month');
        $shift = strtolower(trim($shift));
        if ($shift === 'prev') {
            if ($grain === 'year') {
                $out['year'] = $year - 1;
            } else {
                $month--;
                if ($month < 1) {
                    $month = 12;
                    $year--;
                }
                $out['year'] = $year;
                $out['month'] = $month;
            }
            return $out;
        }
        if ($shift === 'prev_year') {
            $out['year'] = $year - 1;
            return $out;
        }
        return $out;
    }

    /**
     * @return array{start:int,end:int}
     */
    public static function dayBounds(int $year, int $month, int $day): array
    {
        return [
            'start' => (int)mktime(0, 0, 0, $month, $day, $year),
            'end' => (int)mktime(23, 59, 59, $month, $day, $year),
        ];
    }

    public static function ttlSeconds(string $kind): int
    {
        switch ($kind) {
            case '1h':
                return 3600;
            case '1d':
                return 86400;
            case '1mo':
                return 86400 * 30;
            case '3mo':
                return 86400 * 90;
            case '1y':
                return 86400 * 365;
            default:
                return 86400;
        }
    }

    public static function normalizeTtl(string $kind, string $audience = ''): string
    {
        $kind = strtolower(trim($kind));
        if (!in_array($kind, self::TTL_KINDS, true)) {
            return '1d';
        }
        $aud = $audience !== '' ? self::normalizeAudience($audience) : '';
        if ($aud === 'guest' && !in_array($kind, self::TTL_KINDS_GUEST, true)) {
            return '1d';
        }
        return $kind;
    }

    public static function normalizeAudience(string $audience): string
    {
        $audience = strtolower(trim($audience));
        return in_array($audience, self::AUDIENCES, true) ? $audience : 'guest';
    }

    /**
     * @param mixed $v
     */
    private static function sanitizeScalar($v): string
    {
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_int($v) || is_float($v)) {
            return (string)$v;
        }
        $s = trim((string)$v);
        if (strlen($s) > 128) {
            $s = substr($s, 0, 128);
        }
        return $s;
    }
}
