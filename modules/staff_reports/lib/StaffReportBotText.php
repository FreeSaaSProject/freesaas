<?php
declare(strict_types=1);

/**
 * Compact staff day-report text for Telegram/Max (not the standing-ticket comment).
 * Mirrors /audio/calendar/day-report header + quality block, without sessions/team tables.
 */
final class StaffReportBotText
{
    /**
     * @param array<string,mixed> $report DayRatingReport::build() shape
     */
    public static function formatFromReport(array $report): string
    {
        if (empty($report['ok'])) {
            return t('staff_reports.bot.report_empty');
        }
        $date = (string)($report['date'] ?? '');
        $header = is_array($report['header'] ?? null) ? $report['header'] : [];
        $quality = is_array($report['quality'] ?? null) ? $report['quality'] : [];

        return self::formatParts($date, $header, $quality);
    }

    /**
     * @param array<string,mixed> $quality DayQualityReport::build() shape
     * @param array<string,mixed> $header optional DayRatingReport header fields
     */
    public static function formatQuality(string $date, array $quality, array $header = []): string
    {
        return self::formatParts($date, $header, $quality);
    }

    /**
     * @param array<string,mixed> $header
     * @param array<string,mixed> $quality
     */
    private static function formatParts(string $date, array $header, array $quality): string
    {
        $lines = [];
        $lines[] = t('staff_reports.bot.report_title', ['date' => $date !== '' ? $date : '—']);

        $score = $header['score'] ?? null;
        $lines[] = t('staff_reports.bot.header_score', [
            'score' => $score !== null && $score !== '' ? (string)$score : '—',
        ]);
        if ($header !== []) {
            $lines[] = t('staff_reports.bot.header_records', [
                'n' => (string)(int)($header['records'] ?? 0),
            ]);
            $lines[] = t('staff_reports.bot.header_playtime', [
                'time' => self::fmtSec((int)($header['playtime'] ?? 0)),
            ]);
            if (isset($header['work_sec'])) {
                $lines[] = t('staff_reports.bot.header_work', [
                    'time' => self::fmtSec((int)$header['work_sec']),
                ]);
            }
            if (!empty($header['active_from']) && !empty($header['active_to'])) {
                $lines[] = t('staff_reports.bot.header_active', [
                    'from' => date('H:i', (int)$header['active_from']),
                    'to' => date('H:i', (int)$header['active_to']),
                ]);
            }
        }

        $lines[] = '';
        if ($quality === [] || empty($quality['enabled'])) {
            $lines[] = t('staff_reports.bot.quality_off');
            return self::clip(implode("\n", $lines));
        }

        $lines[] = t('staff_reports.bot.quality_title');
        if (!empty($quality['bonus_eligible'])) {
            $lines[] = t('staff_reports.bot.bonus_ok', [
                'sum' => (string)(int)($quality['bonus_sum'] ?? 0),
            ]);
        } else {
            $lines[] = t('staff_reports.bot.bonus_no', [
                'sum' => (string)(int)($quality['bonus_sum_potential'] ?? $quality['bonus_sum'] ?? 0),
            ]);
        }
        $missed = (int)($quality['bonus_sum_missed'] ?? 0);
        if ($missed > 0 && !empty($quality['bonus_eligible'])) {
            $lines[] = t('staff_reports.bot.bonus_missed', ['sum' => (string)$missed]);
        }

        $scripts = is_array($quality['scripts'] ?? null) ? $quality['scripts'] : [];
        if ($scripts === []) {
            $lines[] = t('staff_reports.bot.quality_empty');
            return self::clip(implode("\n", $lines));
        }

        foreach ($scripts as $script) {
            if (!is_array($script)) {
                continue;
            }
            $lines[] = '';
            $name = trim((string)($script['name'] ?? ''));
            $sessN = (int)($script['session_count'] ?? 0);
            $lines[] = '• ' . ($name !== '' ? $name : '#')
                . ' — ' . t('staff_reports.bot.sessions_n', ['n' => (string)$sessN]);

            $dayGates = is_array($script['day_gates'] ?? null) ? $script['day_gates'] : [];
            foreach ($dayGates as $dg) {
                if (!is_array($dg)) {
                    continue;
                }
                $label = trim((string)($dg['label'] ?? ''));
                if ($label === '') {
                    $metricId = (string)($dg['metric'] ?? '');
                    $label = class_exists('DayQualityMetrics', false)
                        ? DayQualityMetrics::metricLabel($metricId)
                        : $metricId;
                }
                if (!empty($dg['skipped'])) {
                    $lines[] = '  ○ ' . $label . ' — ' . t('staff_reports.bot.gate_skip');
                    continue;
                }
                $color = (string)($dg['color'] ?? '');
                $emoji = self::colorEmoji($color);
                $opSym = class_exists('DayQualityMetrics', false)
                    ? DayQualityMetrics::opSymbol((string)($dg['op'] ?? 'gte'))
                    : (string)($dg['op'] ?? 'gte');
                $lines[] = '  ' . $emoji . ' ' . $label . ' '
                    . (string)($dg['value'] ?? '') . ' ' . $opSym . ' '
                    . (string)($dg['threshold'] ?? '');
            }

            if ($dayGates === []
                && (int)($script['proc_ratio_min'] ?? 0) > 0
                && $script['proc_ratio_pct'] !== null
            ) {
                $emoji = self::colorEmoji((string)($script['proc_ratio_color'] ?? ''));
                $lines[] = '  ' . $emoji . ' ' . t('staff_reports.bot.proc_ratio', [
                    'pct' => (string)$script['proc_ratio_pct'],
                    'min' => (string)(int)$script['proc_ratio_min'],
                ]);
            }

            foreach (is_array($script['parts'] ?? null) ? $script['parts'] : [] as $part) {
                if (!is_array($part)) {
                    continue;
                }
                $color = (string)($part['color'] ?? 'none');
                $emoji = !empty($part['is_scoring']) ? self::colorEmoji($color) : '○';
                $body = (string)($part['name'] ?? '') . ' '
                    . (int)($part['numerator'] ?? 0) . '/' . (int)($part['denominator'] ?? 0);
                if (empty($part['is_scoring'])) {
                    $body .= ' ' . t('staff_reports.bot.ref');
                }
                $lines[] = '  ' . $emoji . ' ' . $body;
            }

            $scriptSum = (int)($script['day_bonus_sum'] ?? 0);
            if ($scriptSum > 0 || array_key_exists('bonus_eligible', $script)) {
                if (!empty($script['bonus_eligible'])) {
                    $lines[] = '  ' . t('staff_reports.bot.script_bonus_ok', ['sum' => (string)$scriptSum]);
                } else {
                    $lines[] = '  ' . t('staff_reports.bot.script_bonus_no', ['sum' => (string)$scriptSum]);
                }
            }
        }

        return self::clip(implode("\n", $lines));
    }

    private static function colorEmoji(string $color): string
    {
        if ($color === 'red') {
            return '🔴';
        }
        if ($color === 'yellow') {
            return '🟡';
        }
        if ($color === 'green') {
            return '🟢';
        }

        return '○';
    }

    private static function fmtSec(int $sec): string
    {
        $sec = max(0, $sec);
        if ($sec >= 3600) {
            return sprintf('%d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60));
        }

        return sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
    }

    private static function clip(string $text): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= 3900) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, 3890)) . "\n…";
    }
}
