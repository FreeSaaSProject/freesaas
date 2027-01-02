<?php
declare(strict_types=1);

/** Small value normalisers for configuration plugins (1C OData values → canonical values). */
final class OnecValue
{
    /** 1C datetime (`2026-05-01T10:30:00`, server time) → unix timestamp, 0 when empty or the 1C "empty date". */
    public static function ts($v): int
    {
        $s = trim((string)$v);
        if ($s === '' || strncmp($s, '0001-01-01', 10) === 0) {
            return 0;
        }
        $t = strtotime($s);

        return $t === false ? 0 : $t;
    }

    /** 1C date → `YYYY-MM-DD` or null. */
    public static function date($v): ?string
    {
        $s = trim((string)$v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m) === 1) {
            return (int)$m[1] >= 1900 && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $m[0] : null;
        }
        $t = self::ts($v);

        return $t > 0 ? date('Y-m-d', $t) : null;
    }

    /** 1C boolean (`true`/`false`, 1/0, "Да"/"Нет"). */
    public static function bool($v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        $s = mb_strtolower(trim((string)$v));

        return in_array($s, ['1', 'true', 'да', 'yes'], true);
    }

    /** Gender text or code → 1 (male), 0 (female), null (unknown). */
    public static function gender($v): ?int
    {
        $s = mb_strtolower(trim((string)$v));
        if (in_array($s, ['male', 'm', 'м', 'муж', 'мужской', '1'], true)) {
            return 1;
        }
        if (in_array($s, ['female', 'f', 'ж', 'жен', 'женский', '0', '2'], true)) {
            return 0;
        }

        return null;
    }

    /** Money amount, never negative (the sink decides the direction). */
    public static function amount($v): float
    {
        return abs(round((float)str_replace(',', '.', (string)$v), 2));
    }
}
