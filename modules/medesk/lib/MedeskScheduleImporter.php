<?php
declare(strict_types=1);

/**
 * Pull schedule records (mediline_records) → base_events.
 * Visit facts (medical_appointments_records_fact) mark arrived; the fact has no schedule-record id.
 * canceled → remove mapped event.
 */
final class MedeskScheduleImporter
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
        if (!MedeskConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedeskSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedeskConfig::apiReady() || !MedeskImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            MedeskSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            MedeskSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        MedeskSyncContext::begin('medesk');
        try {
            $params = [
                'date_from' => MedeskFields::toDmy(date('Y-m-d', strtotime('-7 days'))),
                'date_to' => MedeskFields::toDmy(date('Y-m-d', strtotime('+60 days'))),
            ];
            $branch = MedeskConfig::branchId();
            if ($branch > 0) {
                $params['branch_id'] = $branch;
            }
            $res = MedeskApiClient::rows('getRecords', $params);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'visits failed');
                MedeskSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
                return $stats;
            }

            $facts = [];
            $factRes = MedeskApiClient::rows('getFacts', $params);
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
                    $fact = MedeskFields::factForRecord($full, $facts);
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
                $apply = MedeskImportHub::apply([
                    'external_batch_id' => 'medesk-visits-' . date('YmdHis'),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
                $stats['procedures'] = (int)($apply['created'] ?? 0) + (int)($apply['skipped'] ?? 0);
                if (!empty($apply['error']) && count($stats['sample_errors']) < 8) {
                    $stats['sample_errors'][] = (string)$apply['error'];
                }
            }

            $cursor = MedeskSyncStateRepository::cursor('import_schedule');
            $stats['ok'] = true;
            MedeskSyncStateRepository::mark(
                'import_schedule',
                true,
                '',
                $stats,
                $dryRun ? $cursor : date('Y-m-d H:i:s')
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            MedeskSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            MedeskSyncContext::end();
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
        $id = MedeskFields::appointmentId($row);
        if ($id === '') {
            return $row;
        }
        $one = MedeskApiClient::method('getRecord', ['id' => $id, 'record_id' => $id, 'appointment_id' => $id]);
        if (empty($one['ok'])) {
            return $row;
        }
        $data = $one['data'] ?? null;
        if (is_array($data) && !array_is_list($data)) {
            return $data + $row;
        }
        $rows = MedeskApiClient::asRows($data);
        return $rows[0] ?? $row;
    }

    /**
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>> $procedures
     * @return 'created'|'updated'|'deleted'|'skipped'
     */
    private static function applyRow(array $row, bool $dryRun, array &$procedures): string
    {
        $schedId = MedeskFields::appointmentId($row);
        $cancelled = MedeskFields::visitCancelled($row);

        if (MedeskFields::visitArrived($row)) {
            $proc = self::procedureFromRow($row);
            if ($proc !== null) {
                $procedures[] = $proc;
            }
        }

        if ($cancelled) {
            if ($schedId === '') {
                return 'skipped';
            }
            $local = MedeskIdMapRepository::findLocalId('appointment', $schedId);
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

        $start = MedeskFields::tsFromDatetime((string)($row['time_start'] ?? $row['start'] ?? ''));
        if ($start < 1) {
            return 'skipped';
        }
        $end = MedeskFields::tsFromDatetime((string)($row['time_end'] ?? $row['end'] ?? ''));
        if ($end <= $start) {
            $end = $start + 1800;
        }

        $dcode = MedeskFields::doctorId($row);
        $idOperator = $dcode !== '' ? (MedeskIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = MedeskConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = MedeskFields::patientId($row);
        $idUser = 0;
        if ($pcode !== '') {
            $idUser = MedeskIdMapRepository::findLocalId('client', $pcode) ?? 0;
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
            $name = MedeskFields::fullName($row);
        }
        if ($name === '') {
            $name = 'Medesk #' . $schedId;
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

        $mapped = MedeskIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        MedeskIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function procedureFromRow(array $row): ?array
    {
        $schedId = MedeskFields::appointmentId($row);
        $start = MedeskFields::tsFromDatetime((string)($row['time_start'] ?? ''));
        $end = MedeskFields::tsFromDatetime((string)($row['time_end'] ?? ''));
        if ($start < 1 || $schedId === '') {
            return null;
        }
        if ($end <= $start) {
            $end = $start + 1800;
        }
        $svc = trim((string)($row['service_id'] ?? ''));
        $summ = (float)($row['sum_value'] ?? $row['price'] ?? 0);
        $services = MedeskApiClient::rows('getRecordServices', ['id' => $schedId, 'record_id' => $schedId, 'appointment_id' => $schedId]);
        if (!empty($services['ok'])) {
            foreach ($services['rows'] as $item) {
                $svc = trim((string)($item['service_id'] ?? $item['id'] ?? $svc));
                $summ = (float)($item['price'] ?? $item['sum'] ?? $summ);
                if ($svc !== '') {
                    break;
                }
            }
        }
        $pcode = MedeskFields::patientId($row);
        $dcode = MedeskFields::doctorId($row);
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
