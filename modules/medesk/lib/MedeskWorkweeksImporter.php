<?php
declare(strict_types=1);

/** getSchedule → WorkweeksRepository::assign. */
final class MedeskWorkweeksImporter
{
    /**
     * @return array<string,mixed>
     */
    public static function run(bool $dryRun = false): array
    {
        $stats = [
            'ok' => false,
            'dry_run' => $dryRun,
            'fetched' => 0,
            'assigned' => 0,
            'skipped' => 0,
            'sample_errors' => [],
        ];
        if (!MedeskConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedeskSyncStateRepository::mark('import_workweeks', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedeskConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            MedeskSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            $stats['error'] = 'workweeks module required';
            MedeskSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }

        try {
            $from = MedeskFields::toDmy(date('Y-m-d'));
            $to = MedeskFields::toDmy(date('Y-m-d', strtotime('+14 days')));
            $doctors = MedeskApiClient::rows('getDoctors');
            if (!$doctors['ok']) {
                $stats['error'] = (string)($doctors['error'] ?? 'doctors failed');
                MedeskSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $branch = MedeskConfig::branchId();
            foreach ($doctors['rows'] as $emp) {
                if (!empty($emp['is_deleted']) || !empty($emp['deleted'])) {
                    continue;
                }
                $dcode = trim((string)($emp['id'] ?? $emp['user_id'] ?? ''));
                if ($dcode === '') {
                    continue;
                }
                $operatorId = MedeskIdMapRepository::findLocalId('staff', $dcode) ?? 0;
                if ($operatorId < 1) {
                    $operatorId = MedeskConfig::defaultOperatorId();
                }
                $params = [
                    'user_id' => (int)$dcode,
                    'doctor_id' => (int)$dcode,
                    'date_from' => $from,
                    'date_to' => $to,
                ];
                if ($branch > 0) {
                    $params['branch_id'] = $branch;
                }
                $datesRes = MedeskApiClient::rows('getSchedule', $params);
                if (empty($datesRes['ok'])) {
                    $stats['skipped']++;
                    if (count($stats['sample_errors']) < 5) {
                        $stats['sample_errors'][] = (string)($datesRes['error'] ?? 'schedule failed');
                    }
                    continue;
                }
                $seen = [];
                foreach ($datesRes['rows'] as $day) {
                    $stats['fetched']++;
                    $date = MedeskFields::toYmd((string)($day['date'] ?? $day['day'] ?? $day['time_start'] ?? ''));
                    if ($date === '' || isset($seen[$date])) {
                        continue;
                    }
                    $seen[$date] = true;
                    if ($operatorId < 1) {
                        $stats['skipped']++;
                        continue;
                    }
                    $dayStart = strtotime($date . ' 00:00:00');
                    if ($dayStart === false || $dayStart < 1) {
                        $stats['skipped']++;
                        continue;
                    }
                    if ($dryRun) {
                        $stats['assigned']++;
                        continue;
                    }
                    try {
                        WorkweeksRepository::assign((int)$dayStart, $operatorId, 1, 1, 0, null);
                        $stats['assigned']++;
                    } catch (Throwable $e) {
                        $stats['skipped']++;
                        if (count($stats['sample_errors']) < 5) {
                            $stats['sample_errors'][] = $e->getMessage();
                        }
                    }
                }
            }

            $stats['ok'] = true;
            MedeskSyncStateRepository::mark('import_workweeks', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            MedeskSyncStateRepository::mark('import_workweeks', false, $e->getMessage(), $stats);
            return $stats;
        }
    }
}
