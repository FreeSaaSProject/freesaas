<?php
declare(strict_types=1);

/** Visit doctor-day from web-scripts → WorkweeksRepository::assign. */
final class AdentaWorkweeksImporter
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
        if (!AdentaConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            AdentaSyncStateRepository::mark('import_workweeks', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!AdentaConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            AdentaSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            $stats['error'] = 'workweeks module required';
            AdentaSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
            return $stats;
        }

        try {
            $visits = AdentaApiClient::visits();
            if (!$visits['ok']) {
                $stats['error'] = (string)($visits['error'] ?? 'visits failed');
                AdentaSyncStateRepository::mark('import_workweeks', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $seen = [];
            foreach ($visits['rows'] as $row) {
                $stats['fetched']++;
                if (!empty($row['deleted']) || (int)($row['action'] ?? 1) === 3) {
                    $stats['skipped']++;
                    continue;
                }
                $dcode = trim((string)($row['doctor'] ?? ''));
                $date = AdentaFields::toYmd((string)($row['date'] ?? ''));
                if ($dcode === '' || $date === '') {
                    $stats['skipped']++;
                    continue;
                }
                $key = $dcode . ':' . $date;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $operatorId = AdentaIdMapRepository::findLocalId('staff', $dcode) ?? 0;
                if ($operatorId < 1) {
                    $operatorId = AdentaConfig::defaultOperatorId();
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
            AdentaSyncStateRepository::mark('import_workweeks', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            AdentaSyncStateRepository::mark('import_workweeks', false, $e->getMessage(), $stats);
            return $stats;
        }
    }
}
