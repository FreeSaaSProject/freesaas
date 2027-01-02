<?php
declare(strict_types=1);

/**
 * Pull schedule records (mediline_records) → base_events.
 * Visit facts (medical_appointments_records_fact) mark arrived; the fact has no schedule-record id.
 * canceled → remove mapped event.
 */
final class DentalproScheduleImporter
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
            'facts' => 0,
            'sample_errors' => [],
        ];
        if (!DentalproConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            DentalproSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!DentalproConfig::apiReady() || !DentalproImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            DentalproSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            DentalproSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        DentalproSyncContext::begin('dentalpro');
        try {
            $params = [
                'date_from' => DentalproFields::toDmy(date('Y-m-d', strtotime('-7 days'))),
                'date_to' => DentalproFields::toDmy(date('Y-m-d', strtotime('+60 days'))),
            ];
            $branch = DentalproConfig::branchId();
            if ($branch > 0) {
                $params['branch_id'] = $branch;
            }
            $res = DentalproApiClient::rows('getRecords', $params);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'visits failed');
                DentalproSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
                return $stats;
            }

            $facts = [];
            $factRes = DentalproApiClient::rows('getFacts', $params);
            if (!empty($factRes['ok'])) {
                $facts = $factRes['rows'];
                $stats['facts'] = count($facts);
            } elseif (count($stats['sample_errors']) < 8) {
                $stats['sample_errors'][] = (string)($factRes['error'] ?? 'facts failed');
            }

            $procedures = [];
            foreach ($res['rows'] as $row) {
                $stats['fetched']++;
                try {
                    $full = self::enrich($row);
                    $fact = DentalproFields::factForRecord($full, $facts);
                    if ($fact !== null) {
                        $full['date_completed'] = (string)($fact['time_end'] ?? $fact['time_start'] ?? $fact['date'] ?? '1');
                        $full['status'] = 'completed';
                        if ((float)($full['sum_value'] ?? 0) == 0.0) {
                            $full['sum_value'] = (float)($fact['sum_value'] ?? $fact['amount'] ?? 0);
                        }
                        if (trim((string)($full['service_id'] ?? '')) === '' && trim((string)($fact['service_id'] ?? '')) !== '') {
                            $full['service_id'] = $fact['service_id'];
                        }
                    }
                    $r = self::applyRow($full, $dryRun, $procedures);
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
                $apply = DentalproImportHub::apply([
                    'external_batch_id' => 'dentalpro-visits-' . date('YmdHis'),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
                $stats['procedures'] = (int)($apply['created'] ?? 0) + (int)($apply['skipped'] ?? 0);
                if (!empty($apply['error']) && count($stats['sample_errors']) < 8) {
                    $stats['sample_errors'][] = (string)$apply['error'];
                }
            }

            $cursor = DentalproSyncStateRepository::cursor('import_schedule');
            $stats['ok'] = true;
            DentalproSyncStateRepository::mark(
                'import_schedule',
                true,
                '',
                $stats,
                $dryRun ? $cursor : date('Y-m-d H:i:s')
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            DentalproSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            DentalproSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function enrich(array $row): array
    {
        if (trim((string)($row['time_start'] ?? '')) !== '') {
            return $row;
        }
        $id = DentalproFields::appointmentId($row);
        if ($id === '') {
            return $row;
        }
        $one = DentalproApiClient::method('getRecord', ['id' => $id, 'record_id' => $id, 'appointment_id' => $id]);
        if (empty($one['ok'])) {
            return $row;
        }
        $data = $one['data'] ?? null;
        if (is_array($data) && !array_is_list($data)) {
            return $data + $row;
        }
        $rows = DentalproApiClient::asRows($data);
        return $rows[0] ?? $row;
    }

    /**
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>> $procedures
     * @return 'created'|'updated'|'deleted'|'skipped'
     */
    private static function applyRow(array $row, bool $dryRun, array &$procedures): string
    {
        $schedId = DentalproFields::appointmentId($row);
        $cancelled = DentalproFields::visitCancelled($row);

        if (DentalproFields::visitArrived($row)) {
            $proc = self::procedureFromRow($row);
            if ($proc !== null) {
                $procedures[] = $proc;
            }
        }

        if ($cancelled) {
            if ($schedId === '') {
                return 'skipped';
            }
            $local = DentalproIdMapRepository::findLocalId('appointment', $schedId);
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

        $start = DentalproFields::tsFromDatetime((string)($row['time_start'] ?? $row['start'] ?? ''));
        if ($start < 1) {
            return 'skipped';
        }
        $end = DentalproFields::tsFromDatetime((string)($row['time_end'] ?? $row['end'] ?? ''));
        if ($end <= $start) {
            $end = $start + 1800;
        }

        $dcode = DentalproFields::doctorId($row);
        $idOperator = $dcode !== '' ? (DentalproIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = DentalproConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = DentalproFields::patientId($row);
        $idUser = 0;
        if ($pcode !== '') {
            $idUser = DentalproIdMapRepository::findLocalId('client', $pcode) ?? 0;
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
        if ($name === '') {
            $name = DentalproFields::fullName($row);
        }
        if ($name === '') {
            $name = 'DentalPRO #' . $schedId;
        }

        $data = [
            'id_operator' => $idOperator,
            'id_user' => $idUser,
            'dtstart' => $start,
            'dtend' => $end,
            'descr' => trim((string)($row['last_comment'] ?? $row['comment'] ?? '')),
            'phone' => $phone,
            'name' => $name,
            'is_block' => 0,
            'items' => [],
            'id_branch' => 0,
        ];

        $mapped = DentalproIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        DentalproIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function procedureFromRow(array $row): ?array
    {
        $schedId = DentalproFields::appointmentId($row);
        $start = DentalproFields::tsFromDatetime((string)($row['time_start'] ?? ''));
        $end = DentalproFields::tsFromDatetime((string)($row['time_end'] ?? ''));
        if ($start < 1 || $schedId === '') {
            return null;
        }
        if ($end <= $start) {
            $end = $start + 1800;
        }
        $svc = trim((string)($row['service_id'] ?? ''));
        $summ = (float)($row['sum_value'] ?? $row['price'] ?? 0);
        $services = DentalproApiClient::rows('getRecordServices', ['id' => $schedId, 'record_id' => $schedId, 'appointment_id' => $schedId]);
        if (!empty($services['ok'])) {
            foreach ($services['rows'] as $item) {
                $svc = trim((string)($item['service_id'] ?? $item['id'] ?? $svc));
                $summ = (float)($item['price'] ?? $item['sum'] ?? $summ);
                if ($svc !== '') {
                    break;
                }
            }
        }
        $pcode = DentalproFields::patientId($row);
        $dcode = DentalproFields::doctorId($row);
        $out = [
            'external_id' => 'visit-' . $schedId,
            'dtstart' => $start,
            'dtend' => $end,
            'summ' => $summ,
        ];
        if ($pcode !== '') {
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
