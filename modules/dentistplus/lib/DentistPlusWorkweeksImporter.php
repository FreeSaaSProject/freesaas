<?php
declare(strict_types=1);

/** GET /schedule (max 100 rows) → WorkweeksRepository::assign. */
final class DentistPlusWorkweeksImporter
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
        if (!DentistPlusConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            DentistPlusSyncStateRepository::mark('import_workweeks', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!DentistPlusConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            DentistPlusSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            $stats['error'] = 'workweeks module required';
            DentistPlusSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }

        try {
            $from = date('Y-m-d');
            $to = date('Y-m-d', strtotime('+14 days'));
            $doctors = DentistPlusApiClient::listAll('doctors');
            if (!$doctors['ok']) {
                $stats['error'] = (string)($doctors['error'] ?? 'doctors failed');
                DentistPlusSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $branch = DentistPlusConfig::branchId();
            foreach ($doctors['rows'] as $emp) {
                if (!empty($emp['deleted'])) {
                    continue;
                }
                $dcode = trim((string)($emp['id'] ?? ''));
                if ($dcode === '') {
                    continue;
                }
                $operatorId = DentistPlusIdMapRepository::findLocalId('staff', $dcode) ?? 0;
                if ($operatorId < 1) {
                    $operatorId = DentistPlusConfig::defaultOperatorId();
                }
                $query = [
                    'doctor_id' => (int)$dcode,
                    'date_from' => $from,
                    'date_to' => $to,
                ];
                if ($branch > 0) {
                    $query['branch_id'] = $branch;
                }
                $datesRes = DentistPlusApiClient::getRows('schedule', $query);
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
                    $date = DentistPlusFields::toYmd((string)($day['day'] ?? $day['date'] ?? ''));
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
            DentistPlusSyncStateRepository::mark('import_workweeks', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            DentistPlusSyncStateRepository::mark('import_workweeks', false, $e->getMessage(), $stats);
            return $stats;
        }
    }
}
