<?php
declare(strict_types=1);

/**
 * Pull visits → base_events.
 * completed / date_completed → procedure. canceled or date_canceled → remove mapped event.
 */
final class RenovatioScheduleImporter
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
        if (!RenovatioConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            RenovatioSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!RenovatioConfig::apiReady() || !RenovatioImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            RenovatioSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            RenovatioSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        RenovatioSyncContext::begin('renovatio');
        try {
            $params = [
                'date_from' => RenovatioFields::toDmy(date('Y-m-d', strtotime('-7 days'))),
                'date_to' => RenovatioFields::toDmy(date('Y-m-d', strtotime('+60 days'))),
            ];
            $clinic = RenovatioConfig::clinicId();
            if ($clinic > 0) {
                $params['clinic_id'] = $clinic;
            }
            $res = RenovatioApiClient::rows('getAppointments', $params, true);
            if (!$res['ok']) {
                $res = RenovatioApiClient::rows('getAppointments', $params);
            }
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'visits failed');
                RenovatioSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
                return $stats;
            }

            $procedures = [];
            foreach ($res['rows'] as $row) {
                $stats['fetched']++;
                try {
                    $full = self::enrich($row);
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
                $apply = RenovatioImportHub::apply([
                    'external_batch_id' => 'renovatio-visits-' . date('YmdHis'),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
                $stats['procedures'] = (int)($apply['created'] ?? 0) + (int)($apply['skipped'] ?? 0);
                if (!empty($apply['error']) && count($stats['sample_errors']) < 8) {
                    $stats['sample_errors'][] = (string)$apply['error'];
                }
            }

            $cursor = RenovatioSyncStateRepository::cursor('import_schedule');
            $stats['ok'] = true;
            RenovatioSyncStateRepository::mark(
                'import_schedule',
                true,
                '',
                $stats,
                $dryRun ? $cursor : date('Y-m-d H:i:s')
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            RenovatioSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            RenovatioSyncContext::end();
        }
    }

    /**
     * v2 list returns ids; load the card when time_start is missing.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function enrich(array $row): array
    {
        if (trim((string)($row['time_start'] ?? '')) !== '') {
            return $row;
        }
        $id = RenovatioFields::appointmentId($row);
        if ($id === '') {
            return $row;
        }
        $one = RenovatioApiClient::method('getAppointment', ['id' => $id, 'appointment_id' => $id]);
        if (empty($one['ok'])) {
            return $row;
        }
        $data = $one['data'] ?? null;
        if (is_array($data) && !array_is_list($data)) {
            return $data + $row;
        }
        $rows = RenovatioApiClient::asRows($data);
        return $rows[0] ?? $row;
    }

    /**
     * @param array<string,mixed> $row
     * @param list<array<string,mixed>> $procedures
     * @return 'created'|'updated'|'deleted'|'skipped'
     */
    private static function applyRow(array $row, bool $dryRun, array &$procedures): string
    {
        $schedId = RenovatioFields::appointmentId($row);
        $cancelled = RenovatioFields::visitCancelled($row);

        if (RenovatioFields::visitArrived($row)) {
            $proc = self::procedureFromRow($row);
            if ($proc !== null) {
                $procedures[] = $proc;
            }
        }

        if ($cancelled) {
            if ($schedId === '') {
                return 'skipped';
            }
            $local = RenovatioIdMapRepository::findLocalId('appointment', $schedId);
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

        $start = RenovatioFields::tsFromDatetime((string)($row['time_start'] ?? $row['start'] ?? ''));
        if ($start < 1) {
            return 'skipped';
        }
        $end = RenovatioFields::tsFromDatetime((string)($row['time_end'] ?? $row['end'] ?? ''));
        if ($end <= $start) {
            $end = $start + 1800;
        }

        $dcode = RenovatioFields::doctorId($row);
        $idOperator = $dcode !== '' ? (RenovatioIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = RenovatioConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = RenovatioFields::patientId($row);
        $idUser = 0;
        if ($pcode !== '') {
            $idUser = RenovatioIdMapRepository::findLocalId('client', $pcode) ?? 0;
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
            $name = RenovatioFields::fullName($row);
        }
        if ($name === '') {
            $name = 'Renovatio #' . $schedId;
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

        $mapped = RenovatioIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        RenovatioIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function procedureFromRow(array $row): ?array
    {
        $schedId = RenovatioFields::appointmentId($row);
        $start = RenovatioFields::tsFromDatetime((string)($row['time_start'] ?? ''));
        $end = RenovatioFields::tsFromDatetime((string)($row['time_end'] ?? ''));
        if ($start < 1 || $schedId === '') {
            return null;
        }
        if ($end <= $start) {
            $end = $start + 1800;
        }
        $svc = '';
        $summ = (float)($row['sum_value'] ?? $row['price'] ?? 0);
        $services = RenovatioApiClient::rows('getAppointmentServices', ['id' => $schedId, 'appointment_id' => $schedId]);
        if (!empty($services['ok'])) {
            foreach ($services['rows'] as $item) {
                $svc = trim((string)($item['service_id'] ?? $item['id'] ?? ''));
                $summ = (float)($item['price'] ?? $item['sum'] ?? $summ);
                if ($svc !== '') {
                    break;
                }
            }
        }
        $pcode = RenovatioFields::patientId($row);
        $dcode = RenovatioFields::doctorId($row);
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
