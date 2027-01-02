<?php
declare(strict_types=1);

/** POST /schedule (window ≤ 30 days) → WorkweeksRepository::assign. */
final class MedodsWorkweeksImporter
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
        if (!MedodsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedodsSyncStateRepository::mark('import_workweeks', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedodsConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            MedodsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            $stats['error'] = 'workweeks module required';
            MedodsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }

        try {
            $clinicId = self::resolveClinicId();
            if ($clinicId < 1) {
                $stats['error'] = 'clinic_id missing';
                MedodsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $users = MedodsApiClient::listAll('users');
            if (!$users['ok']) {
                $stats['error'] = (string)($users['error'] ?? 'users failed');
                MedodsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $userIds = [];
            foreach ($users['rows'] as $row) {
                if (array_key_exists('hasAppointment', $row) && empty($row['hasAppointment'])) {
                    continue;
                }
                $id = (int)($row['id'] ?? 0);
                if ($id > 0) {
                    $userIds[] = $id;
                }
            }
            if ($userIds === []) {
                $stats['error'] = 'no doctors to query schedule';
                MedodsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }

            $from = date('Y-m-d');
            $to = date('Y-m-d', strtotime('+14 days'));
            $res = MedodsApiClient::call('POST', 'schedule', [
                'startDate' => $from,
                'endDate' => $to,
                'clinicId' => $clinicId,
                'userIds' => $userIds,
            ]);
            if (empty($res['ok'])) {
                $stats['error'] = (string)($res['error'] ?? 'schedule failed');
                MedodsSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $json = is_array($res['json']) ? $res['json'] : [];
            $grid = is_array($json['grid'] ?? null) ? $json['grid'] : [];
            foreach ($grid as $date => $byUser) {
                if (!is_array($byUser)) {
                    continue;
                }
                $ymd = MedodsFields::toYmd((string)$date);
                $dayStart = $ymd !== '' ? strtotime($ymd . ' 00:00:00') : false;
                foreach ($byUser as $userId => $slot) {
                    if (!is_array($slot)) {
                        continue;
                    }
                    $worktimes = is_array($slot['worktimes'] ?? null) ? $slot['worktimes'] : [];
                    if ($worktimes === []) {
                        continue;
                    }
                    $stats['fetched']++;
                    $dcode = trim((string)$userId);
                    $operatorId = $dcode !== '' ? (MedodsIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
                    if ($operatorId < 1) {
                        $operatorId = MedodsConfig::defaultOperatorId();
                    }
                    if ($operatorId < 1 || $dayStart === false || $dayStart < 1) {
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
            MedodsSyncStateRepository::mark('import_workweeks', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            MedodsSyncStateRepository::mark('import_workweeks', false, $e->getMessage(), $stats);
            return $stats;
        }
    }

    public static function resolveClinicId(): int
    {
        $id = MedodsConfig::clinicId();
        if ($id > 0) {
            return $id;
        }
        $clinics = MedodsApiClient::list('clinics', [], 0, 10);
        if (!empty($clinics['ok']) && $clinics['rows'] !== []) {
            return (int)($clinics['rows'][0]['id'] ?? 0);
        }
        return 0;
    }
}
