<?php
declare(strict_types=1);

/**
 * Busy PostTimeTable intervals → base_events.
 * The published slot has no patient, phone or visit status.
 */
final class IdentScheduleImporter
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
            'created' => 0,
            'updated' => 0,
            'deleted' => 0,
            'skipped' => 0,
            'busy' => 0,
            'sample_errors' => [],
        ];
        if (!IdentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            IdentSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!IdentConfig::apiReady() || !IdentImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            IdentSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            IdentSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        IdentSyncContext::begin('ident');
        try {
            $res = IdentApiClient::intervals();
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'intervals failed');
                IdentSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $branchWanted = IdentConfig::branchId();
            foreach ($res['rows'] as $row) {
                $stats['fetched']++;
                $busy = (int)($row['IsBusy'] ?? $row['is_busy'] ?? 0) === 1;
                if (!$busy) {
                    continue;
                }
                $stats['busy']++;
                $branch = (int)($row['BranchId'] ?? $row['branch_id'] ?? 0);
                if ($branchWanted > 0 && $branch > 0 && $branch !== $branchWanted) {
                    $stats['skipped']++;
                    continue;
                }
                try {
                    $r = self::applyBusy($row, $dryRun);
                    if (isset($stats[$r])) {
                        $stats[$r]++;
                    }
                } catch (Throwable $e) {
                    $stats['skipped']++;
                    if (count($stats['sample_errors']) < 8) {
                        $stats['sample_errors'][] = $e->getMessage();
                    }
                }
            }

            $cursor = IdentSyncStateRepository::cursor('import_schedule');
            $stats['ok'] = true;
            IdentSyncStateRepository::mark(
                'import_schedule',
                true,
                '',
                $stats,
                $dryRun ? $cursor : date('Y-m-d H:i:s')
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            IdentSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            IdentSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     */
    public static function slotId(array $row): string
    {
        $branch = (int)($row['BranchId'] ?? $row['branch_id'] ?? 0);
        $doctor = (int)($row['DoctorId'] ?? $row['doctor_id'] ?? 0);
        $start = trim((string)($row['StartDateTime'] ?? $row['start'] ?? ''));
        if ($doctor < 1 || $start === '') {
            return '';
        }
        return $branch . ':' . $doctor . ':' . $start;
    }

    /**
     * @param array<string,mixed> $row
     * @return 'created'|'updated'|'skipped'
     */
    private static function applyBusy(array $row, bool $dryRun): string
    {
        $schedId = self::slotId($row);
        if ($schedId === '') {
            return 'skipped';
        }
        $start = IdentFields::tsFromDatetime((string)($row['StartDateTime'] ?? $row['start'] ?? ''));
        if ($start < 1) {
            return 'skipped';
        }
        $len = max(1, (int)($row['LengthInMinutes'] ?? $row['length'] ?? 30));
        $end = $start + ($len * 60);

        $dcode = trim((string)($row['DoctorId'] ?? $row['doctor_id'] ?? ''));
        $idOperator = $dcode !== '' ? (IdentIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = IdentConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $data = [
            'id_operator' => $idOperator,
            'id_user' => 0,
            'dtstart' => $start,
            'dtend' => $end,
            'descr' => 'IDENT busy slot',
            'phone' => '',
            'name' => 'IDENT #' . $dcode,
            'is_block' => 1,
            'items' => [],
            'id_branch' => 0,
        ];

        $mapped = IdentIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        IdentIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }
}
