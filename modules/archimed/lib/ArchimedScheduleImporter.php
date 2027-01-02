<?php
declare(strict_types=1);

/**
 * Pull talons → base_events. Status «Убыл» / closed visit → procedure.
 * Deleted talons remove the mapped event.
 */
final class ArchimedScheduleImporter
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
        if (!ArchimedConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            ArchimedSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!ArchimedConfig::apiReady() || !ArchimedImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            ArchimedSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            ArchimedSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        ArchimedSyncContext::begin('archimed');
        try {
            $query = ['withDeleted' => 1];
            $cursor = ArchimedSyncStateRepository::cursor('import_schedule');
            if ($cursor !== '' && !$dryRun) {
                $query['filters[0][field]'] = 'update_datetime';
                $query['filters[0][value]'] = $cursor;
                $query['filters[0][co]'] = '>=';
            }
            $res = ArchimedApiClient::listAll('talons', ArchimedFields::talons(), $query);
            if (!$res['ok']) {
                $from = date('d.m.Y', strtotime('-7 days'));
                $to = date('d.m.Y', strtotime('+14 days'));
                $res = ArchimedApiClient::listAll('talons', ArchimedFields::talons(), [
                    'withDeleted' => 1,
                    'filters[0][field]' => 'date',
                    'filters[0][value]' => $from,
                    'filters[0][co]' => '>=',
                    'filters[1][field]' => 'date',
                    'filters[1][value]' => $to,
                    'filters[1][co]' => '<=',
                ]);
            }
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'talons failed');
                ArchimedSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
                return $stats;
            }

            $procedures = [];
            $maxChanged = $cursor;
            foreach ($res['rows'] as $row) {
                $stats['fetched']++;
                $changed = trim((string)($row['update_datetime'] ?? ''));
                if ($changed !== '' && ($maxChanged === '' || strcmp($changed, $maxChanged) > 0)) {
                    $maxChanged = $changed;
                }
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
                $apply = ArchimedImportHub::apply([
                    'external_batch_id' => 'archimed-treats-' . date('YmdHis'),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
                $stats['procedures'] = (int)($apply['created'] ?? 0) + (int)($apply['skipped'] ?? 0);
                if (!empty($apply['error']) && count($stats['sample_errors']) < 8) {
                    $stats['sample_errors'][] = (string)$apply['error'];
                }
            }

            $stats['ok'] = true;
            ArchimedSyncStateRepository::mark(
                'import_schedule',
                true,
                '',
                $stats,
                $dryRun ? $cursor : $maxChanged
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            ArchimedSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            ArchimedSyncContext::end();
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
        $deleted = !empty($row['deleted']) || (string)($row['deleted'] ?? '') === 'true';

        if (self::isCompleted($row)) {
            $proc = self::procedureFromRow($row);
            if ($proc !== null) {
                $procedures[] = $proc;
            }
        }

        if ($deleted) {
            if ($schedId === '') {
                return 'skipped';
            }
            $local = ArchimedIdMapRepository::findLocalId('appointment', $schedId);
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

        $start = ArchimedFields::tsFromDmyTime(
            (string)($row['date'] ?? ''),
            (string)($row['begintime'] ?? '')
        );
        $end = ArchimedFields::tsFromDmyTime(
            (string)($row['date'] ?? ''),
            (string)($row['endtime'] ?? '')
        );
        if ($start < 1) {
            return 'skipped';
        }
        if ($end <= $start) {
            $end = $start + 1800;
        }

        $dcode = self::doctorId($row);
        $idOperator = $dcode !== '' ? (ArchimedIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = ArchimedConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = trim((string)($row['patient_id'] ?? ''));
        $idUser = 0;
        if ($pcode !== '' && $pcode !== '0') {
            $idUser = ArchimedIdMapRepository::findLocalId('client', $pcode) ?? 0;
        }

        $idBranch = 0;
        if (Config::moduleEnabled('branches')) {
            $roomId = trim((string)($row['room_id'] ?? ''));
            if ($roomId !== '' && $roomId !== '0') {
                $idBranch = ArchimedIdMapRepository::findLocalId('filial', '1') ?? 0;
            }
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
            $name = trim((string)($row['patient_name'] ?? '')) !== ''
                ? (string)$row['patient_name']
                : ('ArchiMed #' . $schedId);
        }
        if ($phone === '') {
            $phone = trim((string)($row['patient_phone'] ?? ''));
        }

        $data = [
            'id_operator' => $idOperator,
            'id_user' => $idUser,
            'dtstart' => $start,
            'dtend' => $end,
            'descr' => trim((string)($row['info'] ?? '')),
            'phone' => $phone,
            'name' => $name,
            'is_block' => 0,
            'items' => [],
            'id_branch' => $idBranch,
        ];

        $mapped = ArchimedIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        ArchimedIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }

    /** @param array<string,mixed> $row */
    public static function isCompleted(array $row): bool
    {
        $status = mb_strtolower(trim((string)($row['status'] ?? '')));
        $sid = (int)($row['status_id'] ?? 0);
        return $sid === 3 || $status === 'убыл' || str_contains($status, 'оказан');
    }

    /** @param array<string,mixed> $row */
    public static function doctorId(array $row): string
    {
        foreach ((array)($row['docs'] ?? []) as $doc) {
            if (is_array($doc) && trim((string)($doc['id'] ?? '')) !== '') {
                return trim((string)$doc['id']);
            }
        }
        return trim((string)($row['doc_id'] ?? ''));
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function procedureFromRow(array $row): ?array
    {
        $schedId = trim((string)($row['id'] ?? ''));
        $pcode = trim((string)($row['patient_id'] ?? ''));
        $dcode = self::doctorId($row);
        $start = ArchimedFields::tsFromDmyTime((string)($row['date'] ?? ''), (string)($row['begintime'] ?? ''));
        $end = ArchimedFields::tsFromDmyTime((string)($row['date'] ?? ''), (string)($row['endtime'] ?? ''));
        if ($start < 1 || $schedId === '') {
            return null;
        }
        $svc = '';
        $summ = 0.0;
        $svcRes = ArchimedApiClient::list('talons/' . rawurlencode($schedId) . '/talonservices', [], [], 1, 50);
        if (!empty($svcRes['ok']) && $svcRes['rows'] !== []) {
            $first = $svcRes['rows'][0];
            $svc = trim((string)($first['service_id'] ?? $first['id'] ?? ''));
            $summ = (float)($first['cost'] ?? $first['price'] ?? 0);
        }
        $out = [
            'external_id' => 'talon-' . $schedId,
            'dtstart' => $start,
            'dtend' => $end > $start ? $end : $start + 1800,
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
