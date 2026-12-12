<?php
declare(strict_types=1);

/** Staff bot: compact day-report for own shifts (cabinet audio_reports). */
final class StaffReportsBotPlugin
{
    private const DAYS_BACK = 14;

    public static function register(): void
    {
        if (!ModuleManager::isEnabled('bots') || !class_exists('BotPlugins', false)) {
            return;
        }

        BotPlugins::register('audio_reports', [
            'priority' => 26,
            'audiences' => ['staff'],
            'label' => 'bots.catalog.staff.audio_reports',
            'module' => 'staff_reports',
            'cabinet_buttons' => static function (array $ctx): array {
                if (($ctx['audience'] ?? '') !== 'staff') {
                    return [];
                }
                $user = is_array($ctx['user'] ?? null) ? $ctx['user'] : null;
                $uid = (int)($user['id'] ?? 0);
                if ($uid < 1) {
                    return [];
                }
                return [[[
                    'text' => t('bots.catalog.staff.audio_reports'),
                    'callback_data' => 'audio_reports',
                ]]];
            },
            'handle_callback' => static function (array $ctx) {
                if (($ctx['audience'] ?? '') !== 'staff') {
                    return null;
                }
                $data = (string)($ctx['callback_data'] ?? '');
                if ($data !== 'audio_reports' && !preg_match('/^audio_reports_d(\d{8})$/', $data)) {
                    return null;
                }
                $user = is_array($ctx['user'] ?? null) ? $ctx['user'] : null;
                $uid = (int)($user['id'] ?? 0);
                if ($uid < 1) {
                    return true;
                }
                return Auth::runAs($uid, static function () use ($ctx, $data, $uid) {
                    if ($data === 'audio_reports') {
                        self::showList($ctx, $uid);
                        return true;
                    }
                    if (preg_match('/^audio_reports_d(\d{8})$/', $data, $m)) {
                        $ymd = substr($m[1], 0, 4) . '-' . substr($m[1], 4, 2) . '-' . substr($m[1], 6, 2);
                        self::showDay($ctx, $uid, $ymd);
                        return true;
                    }
                    return true;
                });
            },
        ]);
    }

    /** @param array<string,mixed> $ctx */
    private static function showList(array $ctx, int $uid): void
    {
        $dates = self::recentShiftDates($uid);
        $kbRows = [];
        foreach ($dates as $ymd) {
            $ts = strtotime($ymd . ' 12:00:00');
            $label = $ts !== false ? date('d.m.Y', $ts) : $ymd;
            $kbRows[] = [[
                'text' => $label,
                'callback_data' => 'audio_reports_d' . str_replace('-', '', $ymd),
            ]];
        }
        $kbRows[] = [[
            'text' => t('bots.cabinet.refresh'),
            'callback_data' => 'cabinet',
        ]];
        $kb = ['inline_keyboard' => $kbRows];
        if ($dates === []) {
            BotClient::replyUi($ctx, t('staff_reports.bot.list_empty'), $kb);
            return;
        }
        BotClient::replyUi($ctx, t('staff_reports.bot.list_title'), $kb);
    }

    /** @param array<string,mixed> $ctx */
    private static function showDay(array $ctx, int $uid, string $ymd): void
    {
        $kb = ['inline_keyboard' => [[
            ['text' => t('staff_reports.bot.back_list'), 'callback_data' => 'audio_reports'],
            ['text' => t('bots.cabinet.refresh'), 'callback_data' => 'cabinet'],
        ]]];

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            BotClient::replyUi($ctx, t('staff_reports.bot.bad_day'), $kb);
            return;
        }

        $dayStart = strtotime($ymd . ' 00:00:00');
        if ($dayStart === false) {
            BotClient::replyUi($ctx, t('staff_reports.bot.bad_day'), $kb);
            return;
        }
        $dayEnd = $dayStart + 86400 - 1;
        $parse = StaffReportRunner::parseStatus($uid, (int)$dayStart, $dayEnd);
        $prefix = '';
        if (!$parse['is_ready'] && (int)$parse['total'] > 0) {
            $prefix = t('staff_reports.bot.processing', [
                'parsed' => (string)(int)$parse['parsed'],
                'total' => (string)(int)$parse['total'],
            ]) . "\n\n";
        }

        if (!class_exists('DayRatingReport', false)) {
            $path = base_path('modules/audio_reports/lib/DayRatingReport.php');
            if (is_file($path)) {
                require_once $path;
            }
        }
        if (!class_exists('DayRatingReport', false)) {
            BotClient::replyUi($ctx, $prefix . t('staff_reports.bot.report_unavailable'), $kb);
            return;
        }

        $report = DayRatingReport::build($uid, $ymd);
        $body = StaffReportBotText::formatFromReport($report);
        BotClient::replyUi($ctx, $prefix . $body, $kb);
    }

    /** @return list<string> Y-m-d newest first */
    private static function recentShiftDates(int $uid): array
    {
        $today = date('Y-m-d');
        $from = date('Y-m-d', time() - self::DAYS_BACK * 86400);
        $dates = [];

        if (ModuleManager::isEnabled('workweeks')
            && class_exists('WorkweeksRepository', false)
        ) {
            $res = WorkweeksRepository::list([
                'user_id' => $uid,
                'date_from' => $from,
                'date_to' => $today,
                'limit' => 40,
                'order' => 'w.DT DESC',
            ]);
            foreach ($res['items'] ?? [] as $row) {
                $dt = (int)($row['dt'] ?? 0);
                if ($dt > 0) {
                    $dates[date('Y-m-d', $dt)] = true;
                }
            }
        }

        // Always offer yesterday even if no workweek row.
        $yday = date('Y-m-d', time() - 86400);
        $dates[$yday] = true;

        if ($dates === []) {
            for ($i = 1; $i <= self::DAYS_BACK; $i++) {
                $dates[date('Y-m-d', time() - $i * 86400)] = true;
            }
        }

        $out = array_keys($dates);
        rsort($out);
        return array_values($out);
    }
}
