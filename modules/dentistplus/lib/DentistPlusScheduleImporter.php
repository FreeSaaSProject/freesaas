<?php
declare(strict_types=1);

/**
 * Pull visits → base_events.
 * came|in_chair → procedure. is_cancelled or did_not_come → remove mapped event.
 */
final class DentistPlusScheduleImporter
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
            'procedures' => 0,
            'sample_errors' => [],
        ];
        if (!DentistPlusConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            DentistPlusSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!DentistPlusConfig::apiReady() || !DentistPlusImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            DentistPlusSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            DentistPlusSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        DentistPlusSyncContext::begin('dentistplus');
        try {
            $query = [
                'date_from' => date('Y-m-d', strtotime('-7 days')),
                'date_to' => date('Y-m-d', strtotime('+60 days')),
                'with_deleted' => '1',
                'detailed' => '1',
            ];
            $cursor = DentistPlusSyncStateRepository::cursor('import_schedule');
            if ($cursor !== '' && !$dryRun) {
                $query['modified_after'] = $cursor;
            }
            $branch = DentistPlusConfig::branchId();
            if ($branch > 0) {
                $query['branch_id'] = $branch;
            }
            $res = DentistPlusApiClient::listAll('visits', $query, 50, 200);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'visits failed');
                DentistPlusSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
                return $stats;
            }

            $procedures = [];
            foreach ($res['rows'] as $row) {
                $stats['fetched']++;
                try {
                    $r = self::applyRow($row, $dryRun, $procedures);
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

            if ($procedures !== []) {
                $apply = DentistPlusImportHub::apply([
                    'external_batch_id' => 'dentistplus-visits-' . date('YmdHis'),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
                $stats['procedures'] = (int)($apply['created'] ?? 0) + (int)($apply['skipped'] ?? 0);
                if (!empty($apply['error']) && count($stats['sample_errors']) < 8) {
                    $stats['sample_errors'][] = (string)$apply['error'];
                }
            }

            $stats['ok'] = true;
            DentistPlusSyncStateRepository::mark(
                'import_schedule',
                true,
                '',
                $stats,
                $dryRun ? $cursor : date('Y-m-d H:i:s')
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            DentistPlusSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            DentistPlusSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>> $procedures
     * @return 'created'|'updated'|'deleted'|'skipped'
     */
    private static function applyRow(array $row, bool $dryRun, array &$procedures): string
    {
        $schedId = trim((string)($row['id'] ?? ''));
        $cancelled = DentistPlusFields::visitCancelled($row);

        if (DentistPlusFields::visitArrived($row)) {
            $proc = self::procedureFromRow($row);
            if ($proc !== null) {
                $procedures[] = $proc;
            }
        }

        if ($cancelled) {
            if ($schedId === '') {
                return 'skipped';
            }
            $local = DentistPlusIdMapRepository::findLocalId('appointment', $schedId);
            if ($local !== null && $local > 0 && !$dryRun) {
                if (EventsRepository::find($local) !== null) {
                    EventsRepository::delete($local);
                }
            }
            return $local !== null ? 'deleted' : 'skipped';
        }

        if ($schedId === '' || $schedId === '0') {
            return 'skipped';
        }

        $start = DentistPlusFields::tsFromDatetime((string)($row['start'] ?? ''));
        if ($start < 1) {
            return 'skipped';
        }
        $end = DentistPlusFields::tsFromDatetime((string)($row['end'] ?? ''));
        if ($end <= $start) {
            $end = $start + 1800;
        }

        $dcode = DentistPlusFields::nestedId($row['doctor'] ?? $row['doctor_id'] ?? '');
        $idOperator = $dcode !== '' ? (DentistPlusIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = DentistPlusConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = DentistPlusFields::nestedId($row['patient'] ?? $row['patient_id'] ?? '');
        $idUser = 0;
        if ($pcode !== '' && $pcode !== '0') {
            $idUser = DentistPlusIdMapRepository::findLocalId('client', $pcode) ?? 0;
        }

        $name = '';
        $phone = '';
        if ($idUser > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($idUser);
            if ($c !== null) {
                $name = (string)($c['name'] ?? '');
                $phone = (string)($c['tel'] ?? '');
            }
        }
        if ($name === '' && is_array($row['patient'] ?? null)) {
            $name = DentistPlusFields::fullName($row['patient']);
        }
        if ($name === '') {
            $name = 'Dentist Plus #' . $schedId;
        }

        $data = [
            'id_operator' => $idOperator,
            'id_user' => $idUser,
            'dtstart' => $start,
            'dtend' => $end,
            'descr' => trim((string)($row['description'] ?? '')),
            'phone' => $phone,
            'name' => $name,
            'is_block' => 0,
            'items' => [],
            'id_branch' => 0,
        ];

        $mapped = DentistPlusIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        DentistPlusIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function procedureFromRow(array $row): ?array
    {
        $schedId = trim((string)($row['id'] ?? ''));
        $start = DentistPlusFields::tsFromDatetime((string)($row['start'] ?? ''));
        $end = DentistPlusFields::tsFromDatetime((string)($row['end'] ?? ''));
        if ($start < 1 || $schedId === '') {
            return null;
        }
        if ($end <= $start) {
            $end = $start + 1800;
        }
        $svc = '';
        $summ = (float)($row['price'] ?? 0);
        foreach ((array)($row['teeth'] ?? []) as $tooth) {
            if (!is_array($tooth)) {
                continue;
            }
            foreach ((array)($tooth['services'] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $svc = trim((string)($item['id'] ?? ''));
                $summ = (float)($item['final_price'] ?? $item['price_original'] ?? $summ);
                break 2;
            }
        }
        $pcode = DentistPlusFields::nestedId($row['patient'] ?? $row['patient_id'] ?? '');
        $dcode = DentistPlusFields::nestedId($row['doctor'] ?? $row['doctor_id'] ?? '');
        $out = [
            'external_id' => 'visit-' . $schedId,
            'dtstart' => $start,
            'dtend' => $end,
            'summ' => $summ,
        ];
        if ($pcode !== '' && $pcode !== '0') {
            $out['client_external_id'] = $pcode;
        }
        if ($dcode !== '') {
            $out['staff_external_id'] = $dcode;
        }
        if ($svc !== '') {
            $out['service_external_id'] = $svc;
        }
        return $out;
    }
}
