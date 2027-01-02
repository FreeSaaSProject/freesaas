<?php
declare(strict_types=1);

/**
 * Pull appointments → base_events.
 * arrived/serviced/billed/paid → procedure. canceled_* / failed → remove mapped event.
 */
final class MedodsScheduleImporter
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
        if (!MedodsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedodsSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedodsConfig::apiReady() || !MedodsImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            MedodsSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            MedodsSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        MedodsSyncContext::begin('medods');
        try {
            $query = [
                'dateStart' => date('Y-m-d', strtotime('-7 days')),
                'dateEnd' => date('Y-m-d', strtotime('+60 days')),
            ];
            $cursor = MedodsSyncStateRepository::cursor('import_schedule');
            if ($cursor !== '' && !$dryRun && ctype_digit($cursor)) {
                $query['updatedAtAfter'] = $cursor;
            }
            $clinicId = MedodsConfig::clinicId();
            if ($clinicId > 0) {
                $query['clinicId'] = $clinicId;
            }
            $res = MedodsApiClient::listAll('appointments', $query, 50, 100);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'appointments failed');
                MedodsSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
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
                $apply = MedodsImportHub::apply([
                    'external_batch_id' => 'medods-visits-' . date('YmdHis'),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
                $stats['procedures'] = (int)($apply['created'] ?? 0) + (int)($apply['skipped'] ?? 0);
                if (!empty($apply['error']) && count($stats['sample_errors']) < 8) {
                    $stats['sample_errors'][] = (string)$apply['error'];
                }
            }

            $stats['ok'] = true;
            MedodsSyncStateRepository::mark(
                'import_schedule',
                true,
                '',
                $stats,
                $dryRun ? $cursor : (string)time()
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            MedodsSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            MedodsSyncContext::end();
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
        $status = trim((string)($row['status'] ?? ''));

        if (MedodsFields::isArrivedStatus($status)) {
            $proc = self::procedureFromRow($row);
            if ($proc !== null) {
                $procedures[] = $proc;
            }
        }

        if (MedodsFields::isCanceledStatus($status)) {
            if ($schedId === '') {
                return 'skipped';
            }
            $local = MedodsIdMapRepository::findLocalId('appointment', $schedId);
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

        $start = MedodsFields::tsFromDateTime((string)($row['date'] ?? ''), (string)($row['time'] ?? ''));
        if ($start < 1) {
            return 'skipped';
        }
        $durationMin = (int)($row['duration'] ?? 30);
        $end = $start + max(300, $durationMin * 60);

        $dcode = trim((string)($row['userId'] ?? ''));
        $idOperator = $dcode !== '' ? (MedodsIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = MedodsConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = trim((string)($row['clientId'] ?? ''));
        $idUser = 0;
        if ($pcode !== '' && $pcode !== '0') {
            $idUser = MedodsIdMapRepository::findLocalId('client', $pcode) ?? 0;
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
            $name = 'MEDODS #' . $schedId;
        }

        $note = trim((string)($row['note'] ?? ''));
        $clientComment = trim((string)($row['clientComment'] ?? ''));
        $descr = trim($note . ($note !== '' && $clientComment !== '' ? "\n" : '') . $clientComment);

        $data = [
            'id_operator' => $idOperator,
            'id_user' => $idUser,
            'dtstart' => $start,
            'dtend' => $end,
            'descr' => $descr,
            'phone' => $phone,
            'name' => $name,
            'is_block' => 0,
            'items' => [],
            'id_branch' => 0,
        ];

        $mapped = MedodsIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        MedodsIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function procedureFromRow(array $row): ?array
    {
        $schedId = trim((string)($row['id'] ?? ''));
        $start = MedodsFields::tsFromDateTime((string)($row['date'] ?? ''), (string)($row['time'] ?? ''));
        if ($start < 1 || $schedId === '') {
            return null;
        }
        $durationMin = (int)($row['duration'] ?? 30);
        $svc = '';
        foreach ((array)($row['entryTypeIds'] ?? []) as $id) {
            $svc = trim((string)$id);
            if ($svc !== '') {
                break;
            }
        }
        $pcode = trim((string)($row['clientId'] ?? ''));
        $dcode = trim((string)($row['userId'] ?? ''));
        $out = [
            'external_id' => 'visit-' . $schedId,
            'dtstart' => $start,
            'dtend' => $start + max(300, $durationMin * 60),
            'summ' => 0,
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
