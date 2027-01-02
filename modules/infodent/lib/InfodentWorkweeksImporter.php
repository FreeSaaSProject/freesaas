<?php
declare(strict_types=1);

/** Pull DOCT_SCHEDULE into base_workweeks via assign() (no Auth capability). */
final class InfodentWorkweeksImporter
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
        if (!InfodentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            InfodentSyncStateRepository::mark('import_workweeks', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!InfodentConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            InfodentSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            $stats['error'] = 'workweeks module required';
            InfodentSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }

        try {
            $filials = InfodentApiClient::filialRows();
            $ids = [];
            foreach ($filials as $row) {
                $fid = (int)($row['FILIAL'] ?? 0);
                if ($fid > 0) {
                    $ids[$fid] = true;
                }
            }
            if ($ids === []) {
                $ids[1] = true;
            }
            $from = date('Ymd');
            $to = date('Ymd', strtotime('+14 days'));
            foreach (array_keys($ids) as $fid) {
                $res = InfodentApiClient::call('DOCT_SCHEDULE', [
                    'FILLIST' => (string)$fid,
                    'BDATE' => $from,
                    'FDATE' => $to,
                ], $fid);
                if (!$res['ok']) {
                    $stats['error'] = (string)($res['error'] ?? 'DOCT_SCHEDULE failed');
                    InfodentSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                    return $stats;
                }
                foreach ($res['rows'] as $row) {
                    $stats['fetched']++;
                    $dcode = trim((string)($row['DCODE'] ?? ''));
                    $operatorId = $dcode !== '' ? (InfodentIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
                    if ($operatorId < 1) {
                        $operatorId = InfodentConfig::defaultOperatorId();
                    }
                    if ($operatorId < 1) {
                        $stats['skipped']++;
                        continue;
                    }
                    $date = InfodentXml::ymdToDate((string)($row['WDATE'] ?? ''));
                    $dayStart = $date !== '' ? strtotime($date . ' 00:00:00') : false;
                    if ($dayStart === false || $dayStart < 1) {
                        $stats['skipped']++;
                        continue;
                    }
                    $branchId = null;
                    if (Config::moduleEnabled('branches')) {
                        $mapped = InfodentIdMapRepository::findLocalId('filial', (string)$fid);
                        $branchId = $mapped !== null ? $mapped : null;
                    }
                    $tableId = 0;
                    $dep = trim((string)($row['DEPNUM'] ?? ''));
                    if ($dep !== '') {
                        $cab = InfodentIdMapRepository::findLocalId('department', $dep);
                        if ($cab !== null) {
                            $tableId = $cab;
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
            InfodentSyncStateRepository::mark('import_workweeks', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            InfodentSyncStateRepository::mark('import_workweeks', false, $e->getMessage(), $stats);
            return $stats;
        }
    }
}
