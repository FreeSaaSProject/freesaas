<?php
declare(strict_types=1);

/** Pull intervals → base_workweeks via assign() (no Auth capability). */
final class ArchimedWorkweeksImporter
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
        if (!ArchimedConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            ArchimedSyncStateRepository::mark('import_workweeks', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!ArchimedConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            ArchimedSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            $stats['error'] = 'workweeks module required';
            ArchimedSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }

        try {
            $from = date('d.m.Y');
            $to = date('d.m.Y', strtotime('+14 days'));
            $res = ArchimedApiClient::list('intervals', [], [
                'date_from' => $from,
                'date_to' => $to,
            ], 1, 100);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'intervals failed');
                ArchimedSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($res['rows'] as $doc) {
                $dcode = trim((string)($doc['id'] ?? ''));
                $operatorId = $dcode !== '' ? (ArchimedIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
                if ($operatorId < 1) {
                    $operatorId = ArchimedConfig::defaultOperatorId();
                }
                foreach ((array)($doc['schedules'] ?? []) as $sch) {
                    if (!is_array($sch)) {
                        continue;
                    }
                    $stats['fetched']++;
                    if ($operatorId < 1) {
                        $stats['skipped']++;
                        continue;
                    }
                    $date = ArchimedFields::dmyToYmd((string)($sch['date'] ?? ''));
                    $dayStart = $date !== '' ? strtotime($date . ' 00:00:00') : false;
                    if ($dayStart === false || $dayStart < 1) {
                        $stats['skipped']++;
                        continue;
                    }
                    $branchId = null;
                    if (Config::moduleEnabled('branches')) {
                        $build = trim((string)($sch['build_id'] ?? ''));
                        $mapped = $build !== '' ? ArchimedIdMapRepository::findLocalId('filial', $build) : null;
                        $branchId = $mapped !== null ? $mapped : null;
                    }
                    $tableId = 0;
                    $roomName = mb_strtolower(trim((string)($sch['room'] ?? '')));
                    if ($roomName !== '' && Config::moduleEnabled('cabinets') && class_exists('CabinetsRepository', false)) {
                        $listed = CabinetsRepository::list();
                        $list = is_array($listed['items'] ?? null) ? $listed['items'] : (is_array($listed) ? $listed : []);
                        foreach ($list as $cab) {
                            if (!is_array($cab)) {
                                continue;
                            }
                            if (mb_strtolower(trim((string)($cab['name'] ?? $cab['NAME'] ?? ''))) === $roomName) {
                                $tableId = (int)($cab['id'] ?? $cab['ID'] ?? 0);
                                break;
                            }
                        }
                    }
                    if ($dryRun) {
                        $stats['assigned']++;
                        continue;
                    }
                    try {
                        WorkweeksRepository::assign((int)$dayStart, $operatorId, 1, 1, $tableId, $branchId);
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
            ArchimedSyncStateRepository::mark('import_workweeks', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            ArchimedSyncStateRepository::mark('import_workweeks', false, $e->getMessage(), $stats);
            return $stats;
        }
    }
}
