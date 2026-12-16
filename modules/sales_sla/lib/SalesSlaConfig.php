<?php
declare(strict_types=1);

/** cfg/modules/sales_sla.ini → [sales_sla] sla_hours (first-touch target, default 4). */
final class SalesSlaConfig
{
    public const SECTION = 'sales_sla';
    public const DEFAULT_SLA_HOURS = 4;

    public static function slaHours(): int
    {
        $v = (int)Config::get(self::SECTION, 'sla_hours', self::DEFAULT_SLA_HOURS);

        return ($v >= 1 && $v <= 720) ? $v : self::DEFAULT_SLA_HOURS;
    }
}
