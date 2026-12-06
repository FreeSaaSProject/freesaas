<?php
declare(strict_types=1);

/**
 * Pull YClients records (+ optional payment cash_moves) through ImportApply.
 * Requires import module + procedures (soft).
 */
final class YclientsRecordsImporter
{
    /**
     * @return array{
     *   ok:bool,
     *   dry_run:bool,
     *   fetched:int,
     *   batch_id?:int,
     *   created?:int,
     *   updated?:int,
     *   skipped?:int,
     *   errors?:int,
     *   error?:string,
     *   from?:string,
     *   to?:string
     * }
     */
    public static function run(string $from, string $to, bool $dryRun = false): array
    {
        $stats = [
            'ok' => false,
            'dry_run' => $dryRun,
            'fetched' => 0,
            'from' => $from,
            'to' => $to,
        ];

        if (!YclientsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            YclientsSyncStateRepository::mark('import_records', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!YclientsConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            YclientsSyncStateRepository::mark('import_records', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!YclientsIdMapRepository::tableReady()) {
            $stats['error'] = 'import id map missing — enable import module and migrate';
            YclientsSyncStateRepository::mark('import_records', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!Config::moduleEnabled('import') || !is_file(base_path('modules/import/lib/ImportApply.php'))) {
            $stats['error'] = 'import module required';
            YclientsSyncStateRepository::mark('import_records', false, (string)$stats['error'], $stats);
            return $stats;
        }
        require_once base_path('modules/import/lib/ImportIdMapRepository.php');
        require_once base_path('modules/import/lib/ImportBatchesRepository.php');
        require_once base_path('modules/import/lib/ImportPhone.php');
        require_once base_path('modules/import/lib/ImportApply.php');

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $stats['error'] = 'from/to must be YYYY-MM-DD';
            return $stats;
        }
        if ($from > $to) {
            $stats['error'] = 'from > to';
            return $stats;
        }

        $companyId = YclientsConfig::companyId();
        $tenant = (string)$companyId;
        $procedures = [];
        $cashMoves = [];
        $page = 1;
        $pages = 0;
        while ($page <= 200) {
            $res = YclientsApiClient::listRecords($from, $to, $page, 100);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'records fetch failed');
                YclientsSyncStateRepository::mark('import_records', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $items = $res['items'] ?? [];
            $pages++;
            if ($items === []) {
                break;
            }
            foreach ($items as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $extId = (string)(int)($row['id'] ?? 0);
                if ($extId === '0') {
                    continue;
                }
                $stats['fetched']++;
                // attendance: 0=waiting, 1=arrived, 2=confirmed, -1=cancelled (YC docs vary)
                $attendance = (int)($row['attendance'] ?? 0);
                if ($attendance < 0) {
                    continue;
                }
                $normalized = self::normalizeRecord($tenant, $row);
                if ($normalized !== null) {
                    $procedures[] = $normalized['procedure'];
                    if ($normalized['cash_move'] !== null) {
                        $cashMoves[] = $normalized['cash_move'];
                    }
                }
            }
            if (count($items) < 100) {
                break;
            }
            $page++;
        }

        $payload = [
            'schema_version' => '1',
            'source' => 'yclients',
            'tenant' => $tenant,
            'external_batch_id' => 'yc-records-' . $from . '_' . $to,
            'dry_run' => $dryRun,
            'procedures' => $procedures,
            'cash_moves' => $cashMoves,
            'meta' => ['from' => $from, 'to' => $to, 'pages' => $pages],
        ];
        $result = ImportApply::apply($payload);
        $stats['ok'] = !empty($result['ok']);
        $stats['batch_id'] = (int)($result['batch_id'] ?? 0);
        $stats['created'] = (int)($result['created'] ?? 0);
        $stats['updated'] = (int)($result['updated'] ?? 0);
        $stats['skipped'] = (int)($result['skipped'] ?? 0);
        $stats['errors'] = (int)($result['errors'] ?? 0);
        if (!$stats['ok'] && !empty($result['error'])) {
            $stats['error'] = (string)$result['error'];
        }
        YclientsSyncStateRepository::mark(
            'import_records',
            $stats['ok'],
            (string)($stats['error'] ?? ''),
            $stats,
            $to
        );
        return $stats;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{procedure:array<string,mixed>,cash_move:?array<string,mixed>}|null
     */
    private static function normalizeRecord(string $tenant, array $row): ?array
    {
        $extId = (string)(int)($row['id'] ?? 0);
        if ($extId === '0') {
            return null;
        }
        $companyId = (int)$tenant;
        $dtStart = 0;
        if (!empty($row['datetime'])) {
            $ts = strtotime((string)$row['datetime']);
            $dtStart = $ts !== false ? $ts : 0;
        } elseif (!empty($row['date'])) {
            $ts = strtotime((string)$row['date'] . ' ' . (string)($row['time'] ?? '00:00:00'));
            $dtStart = $ts !== false ? $ts : 0;
        }
        if ($dtStart < 1) {
            return null;
        }
        $length = (int)($row['seance_length'] ?? $row['length'] ?? 0);
        if ($length < 1) {
            $length = 3600;
        }
        $dtEnd = $dtStart + $length;

        $clientExt = (string)(int)($row['client_id'] ?? ($row['client']['id'] ?? 0));
        $staffExt = (string)(int)($row['staff_id'] ?? ($row['staff']['id'] ?? 0));
        $serviceExt = '0';
        $summ = (float)($row['cost'] ?? $row['services_cost'] ?? 0);
        $services = $row['services'] ?? [];
        if (is_array($services) && $services !== []) {
            $first = $services[0];
            if (is_array($first)) {
                $serviceExt = (string)(int)($first['id'] ?? 0);
                if ($summ <= 0) {
                    $summ = (float)($first['cost'] ?? $first['amount'] ?? 0);
                }
            }
        }

        $clientLocal = $clientExt !== '0'
            ? (YclientsIdMapRepository::findLocalId($companyId, 'client', $clientExt) ?? 0)
            : 0;
        $staffLocal = $staffExt !== '0'
            ? (YclientsIdMapRepository::findLocalId($companyId, 'staff', $staffExt) ?? 0)
            : 0;
        $serviceLocal = $serviceExt !== '0'
            ? (YclientsIdMapRepository::findLocalId($companyId, 'service', $serviceExt) ?? 0)
            : 0;

        $procedure = [
            'external_id' => $extId,
            'dtstart' => $dtStart,
            'dtend' => $dtEnd,
            'summ' => $summ,
            'id_user' => $clientLocal,
            'id_operator' => $staffLocal,
            'id_good' => $serviceLocal,
            'client_external_id' => $clientExt !== '0' ? $clientExt : '',
            'staff_external_id' => $staffExt !== '0' ? $staffExt : '',
            'service_external_id' => $serviceExt !== '0' ? $serviceExt : '',
            'notice' => '[yclients] record #' . $extId,
        ];

        $cashMove = null;
        $accountId = YclientsConfig::importLedgerAccountId();
        $typeId = YclientsConfig::importLedgerTypeId();
        if ($accountId > 0 && $typeId > 0 && $summ > 0) {
            $cashMove = [
                'external_id' => 'recpay:' . $extId,
                'account_id' => $accountId,
                'type_id' => $typeId,
                'summ' => $summ,
                'dt' => $dtStart,
                'descr' => 'YClients record #' . $extId,
            ];
        }

        return ['procedure' => $procedure, 'cash_move' => $cashMove];
    }
}
