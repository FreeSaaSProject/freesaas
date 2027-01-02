<?php
declare(strict_types=1);

/** PostTimeTable intervals (busy or free) → WorkweeksRepository::assign per doctor-day. */
final class IdentWorkweeksImporter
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
        if (!IdentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            IdentSyncStateRepository::mark('import_workweeks', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!IdentConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            IdentSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            $stats['error'] = 'workweeks module required';
            IdentSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }

        try {
            $intervals = IdentApiClient::intervals();
            if (!$intervals['ok']) {
                $stats['error'] = (string)($intervals['error'] ?? 'intervals failed');
                IdentSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $branchWanted = IdentConfig::branchId();
            $seen = [];
            foreach ($intervals['rows'] as $row) {
                $stats['fetched']++;
                $branch = (int)($row['BranchId'] ?? $row['branch_id'] ?? 0);
                if ($branchWanted > 0 && $branch > 0 && $branch !== $branchWanted) {
                    $stats['skipped']++;
                    continue;
                }
                $dcode = trim((string)($row['DoctorId'] ?? $row['doctor_id'] ?? ''));
                $date = IdentFields::toYmd((string)($row['StartDateTime'] ?? $row['start'] ?? ''));
                if ($dcode === '' || $date === '') {
                    $stats['skipped']++;
                    continue;
                }
                $key = $dcode . ':' . $date;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $operatorId = IdentIdMapRepository::findLocalId('staff', $dcode) ?? 0;
                if ($operatorId < 1) {
                    $operatorId = IdentConfig::defaultOperatorId();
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

            $stats['ok'] = true;
            IdentSyncStateRepository::mark('import_workweeks', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            IdentSyncStateRepository::mark('import_workweeks', false, $e->getMessage(), $stats);
            return $stats;
        }
    }
}
