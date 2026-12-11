<?php
declare(strict_types=1);

final class YandexScheduleExporter
{
    public static function pushSchedule(): array
    {
        $horizon = YandexMapsConfig::horizonDays();
        $days = [];
        $today = strtotime(date('Y-m-d'));
        for ($i = 0; $i < $horizon; $i++) {
            $date = date('Y-m-d', $today + $i * 86400);
            $slots = [];
            if (class_exists('BookingAvailability', false)) {
                $avail = BookingAvailability::forDay($date, [], 0);
                $slots = is_array($avail['operators'] ?? null) ? $avail['operators'] : [];
            }
            $days[] = ['date' => $date, 'operators' => $slots];
        }
        return YandexPartnerClient::pushSchedulePayload(['days' => $days]);
    }
}
