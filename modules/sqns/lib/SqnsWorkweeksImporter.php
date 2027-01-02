<?php
declare(strict_types=1);

/**
 * Free dates from /resource/{id}/date plus visits of the day → WorkweeksRepository::assign.
 * Public API has no doctor-shift list.
 */
final class SqnsWorkweeksImporter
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
        if (!SqnsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            SqnsSyncStateRepository::mark('import_workweeks', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!SqnsConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            SqnsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            $stats['error'] = 'workweeks module required';
            SqnsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }

        try {
            $serviceIds = self::serviceIds();
            if ($serviceIds === []) {
                $stats['error'] = 'no services to query free dates';
                SqnsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $from = date('Y-m-d');
            $to = date('Y-m-d', strtotime('+14 days'));
            $employees = SqnsApiClient::listAll('api/v2/employee');
            if (!$employees['ok']) {
                $stats['error'] = (string)($employees['error'] ?? 'employees failed');
                SqnsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($employees['rows'] as $emp) {
                $dcode = trim((string)($emp['id'] ?? ''));
                if ($dcode === '') {
                    continue;
                }
                $operatorId = SqnsIdMapRepository::findLocalId('staff', $dcode) ?? 0;
                if ($operatorId < 1) {
                    $operatorId = SqnsConfig::defaultOperatorId();
                }
                $datesRes = SqnsApiClient::list('api/v2/resource/' . rawurlencode($dcode) . '/date', [
                    'serviceIds[]' => $serviceIds,
                    'from' => $from,
                    'to' => $to,
                ], 1, 100);
                if (empty($datesRes['ok'])) {
                    $stats['skipped']++;
                    if (count($stats['sample_errors']) < 5) {
                        $stats['sample_errors'][] = (string)($datesRes['error'] ?? 'dates failed');
                    }
                    continue;
                }
                foreach ($datesRes['rows'] as $day) {
                    $stats['fetched']++;
                    if ($operatorId < 1) {
                        $stats['skipped']++;
                        continue;
                    }
                    $date = SqnsFields::toYmd((string)($day['date'] ?? $day['datetime'] ?? ''));
                    $dayStart = $date !== '' ? strtotime($date . ' 00:00:00') : false;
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
            $visits = SqnsApiClient::listAll('api/v2/visit', [
                'dateFrom' => $from,
                'dateTill' => $to,
            ], 50, 100);
            if (!empty($visits['ok'])) {
                $seen = [];
                foreach ($visits['rows'] as $visit) {
                    if (!empty($visit['deleted']) || (int)($visit['attendance'] ?? 0) === -1) {
                        continue;
                    }
                    $dcode = SqnsScheduleImporter::resourceId($visit);
                    $date = SqnsFields::toYmd((string)($visit['datetime'] ?? ''));
                    $key = $dcode . ':' . $date;
                    if ($dcode === '' || $date === '' || isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $stats['fetched']++;
                    $operatorId = SqnsIdMapRepository::findLocalId('staff', $dcode) ?? 0;
                    if ($operatorId < 1) {
                        $operatorId = SqnsConfig::defaultOperatorId();
                    }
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
            SqnsSyncStateRepository::mark('import_workweeks', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            SqnsSyncStateRepository::mark('import_workweeks', false, $e->getMessage(), $stats);
            return $stats;
        }
    }

    /** @return list<int> */
    private static function serviceIds(): array
    {
        $res = SqnsApiClient::listAll('api/v2/service');
        if (empty($res['ok'])) {
            return [];
        }
        $ids = [];
        foreach ($res['rows'] as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }
}
