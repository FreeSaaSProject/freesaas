<?php
declare(strict_types=1);

/**
 * Push compact day-report to staff bot when the day is fully parsed.
 * Re-sends when eligible reward sum changes (e.g. after dictionary enrichment).
 */
final class StaffReportBotPush
{
    /**
     * @param array<string,mixed> $bounds StaffReportRunner day bounds (date, day_start, day_end, …)
     * @param array<string,mixed> $quality DayQualityReport payload
     * @param array<string,mixed> $header optional DayRatingReport header
     */
    public static function maybeSend(
        int $employeeId,
        array $bounds,
        array $quality,
        int $offerSum,
        array $header = []
    ): void {
        if ($employeeId < 1) {
            return;
        }
        if (!ModuleManager::isEnabled('bots') || !class_exists('BotSend', false)) {
            return;
        }
        $cfg = StaffReportPublisherConfig::read();
        if (empty($cfg['bot_push_enabled'])) {
            return;
        }

        $dayStart = (int)($bounds['day_start'] ?? 0);
        $dayEnd = (int)($bounds['day_end'] ?? 0);
        $date = (string)($bounds['date'] ?? '');
        if ($dayStart < 1 || $dayEnd < 1 || $date === '') {
            return;
        }

        $parse = StaffReportRunner::parseStatus($employeeId, $dayStart, $dayEnd);
        if (!$parse['is_ready']) {
            return;
        }

        $offerSum = max(0, $offerSum);
        $dedupe = 'staff_report:' . $employeeId . ':' . $date . ':sum' . $offerSum;
        if (self::dedupeExists($dedupe)) {
            return;
        }

        if ($header === [] && class_exists('DayRatingReport', false)) {
            try {
                $report = DayRatingReport::build($employeeId, $date);
                if (!empty($report['ok']) && is_array($report['header'] ?? null)) {
                    $header = $report['header'];
                }
                if ($quality === [] && is_array($report['quality'] ?? null)) {
                    $quality = $report['quality'];
                }
            } catch (Throwable $e) {
                error_log('[staff_reports.bot_push] header build: ' . $e->getMessage());
            }
        }

        $text = StaffReportBotText::formatQuality($date, $quality, $header);
        if ($text === '') {
            return;
        }

        try {
            BotSend::enqueue([
                'audience' => 'staff',
                'user_id' => $employeeId,
                'text' => $text,
                'name' => 'staff_report_' . $employeeId . '_' . $date,
                'dedupe_key' => $dedupe,
                'type' => 12,
                'id_event' => $employeeId,
            ]);
        } catch (Throwable $e) {
            error_log('[staff_reports.bot_push] ' . $e->getMessage());
        }
    }

    private static function dedupeExists(string $key): bool
    {
        $key = trim($key);
        if ($key === ''
            || !Database::tableExists('base_telegram_sends')
            || !Database::columnExists('base_telegram_sends', 'DEDUPE_KEY')
        ) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_telegram_sends WHERE DEDUPE_KEY = ? LIMIT 1'
        );
        $st->execute([$key]);

        return (int)$st->fetchColumn() > 0;
    }
}
