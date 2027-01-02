<?php
declare(strict_types=1);

/**
 * Pull visits → base_events.
 * attendance 1 (client came) → procedure. deleted or attendance -1 → remove mapped event.
 */
final class SqnsScheduleImporter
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
        if (!SqnsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            SqnsSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!SqnsConfig::apiReady() || !SqnsImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            SqnsSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            SqnsSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        SqnsSyncContext::begin('sqns');
        try {
            $query = [
                'dateFrom' => date('Y-m-d', strtotime('-7 days')),
                'dateTill' => date('Y-m-d', strtotime('+60 days')),
            ];
            $cursor = SqnsSyncStateRepository::cursor('import_schedule');
            if ($cursor !== '' && !$dryRun && ctype_digit($cursor)) {
                $query['modificate'] = $cursor;
            }
            $res = SqnsApiClient::listAll('api/v2/visit', $query, 50, 100);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'visits failed');
                SqnsSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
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
                $apply = SqnsImportHub::apply([
                    'external_batch_id' => 'sqns-visits-' . date('YmdHis'),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
                $stats['procedures'] = (int)($apply['created'] ?? 0) + (int)($apply['skipped'] ?? 0);
                if (!empty($apply['error']) && count($stats['sample_errors']) < 8) {
                    $stats['sample_errors'][] = (string)$apply['error'];
                }
            }

            $stats['ok'] = true;
            SqnsSyncStateRepository::mark(
                'import_schedule',
                true,
                '',
                $stats,
                $dryRun ? $cursor : (string)time()
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            SqnsSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            SqnsSyncContext::end();
        }
    }

    /**
     * Apply one visit from pull or webhook.
     *
     * @param array<string,mixed> $row
     * @return array{ok:bool,action?:string,error?:string}
     */
    public static function applyIncoming(array $row, bool $dryRun = false): array
    {
        if (!SqnsImportHub::boot()) {
            return ['ok' => false, 'error' => 'import module / id map required'];
        }
        if (!class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            return ['ok' => false, 'error' => 'calendar module / base_events required'];
        }
        $procedures = [];
        try {
            $action = self::applyRow($row, $dryRun, $procedures);
            if ($procedures !== []) {
                SqnsImportHub::apply([
                    'external_batch_id' => 'sqns-wh-visit-' . date('YmdHis'),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
            }
            return ['ok' => true, 'action' => $action];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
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
        $attendance = (int)($row['attendance'] ?? 0);
        $deleted = !empty($row['deleted']) || (string)($row['deleted'] ?? '') === 'true' || $attendance === -1;

        if ($attendance === 1) {
            $proc = self::procedureFromRow($row);
            if ($proc !== null) {
                $procedures[] = $proc;
            }
        }

        if ($deleted) {
            if ($schedId === '') {
                return 'skipped';
            }
            $local = SqnsIdMapRepository::findLocalId('appointment', $schedId);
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

        $start = SqnsFields::tsFromDatetime((string)($row['datetime'] ?? ''));
        if ($start < 1) {
            return 'skipped';
        }
        $duration = 1800;
        foreach ((array)($row['services'] ?? []) as $svc) {
            if (is_array($svc) && (int)($svc['durationSeconds'] ?? 0) > 0) {
                $duration = (int)$svc['durationSeconds'];
                break;
            }
        }
        $end = $start + max(300, $duration);

        $dcode = self::resourceId($row);
        $idOperator = $dcode !== '' ? (SqnsIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1 && $dcode !== '') {
            $idOperator = SqnsIdMapRepository::findLocalId('resource', $dcode) ?? 0;
        }
        if ($idOperator < 1) {
            $idOperator = SqnsConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = trim((string)($row['clientId'] ?? ''));
        $clientData = is_array($row['clientData'] ?? null) ? $row['clientData'] : [];
        if ($pcode === '' && isset($clientData['id'])) {
            $pcode = trim((string)$clientData['id']);
        }
        $idUser = 0;
        if ($pcode !== '' && $pcode !== '0') {
            $idUser = SqnsIdMapRepository::findLocalId('client', $pcode) ?? 0;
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
            $name = SqnsFields::fullName($clientData);
            if ($name === '') {
                $name = 'SQNS #' . $schedId;
            }
        }
        if ($phone === '') {
            $phone = trim((string)($clientData['phone'] ?? ''));
        }

        $data = [
            'id_operator' => $idOperator,
            'id_user' => $idUser,
            'dtstart' => $start,
            'dtend' => $end,
            'descr' => trim((string)($row['comment'] ?? '')),
            'phone' => $phone,
            'name' => $name,
            'is_block' => 0,
            'items' => [],
            'id_branch' => 0,
        ];

        $mapped = SqnsIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        SqnsIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }

    /** @param array<string,mixed> $row */
    public static function resourceId(array $row): string
    {
        $rid = trim((string)($row['resourceId'] ?? ''));
        if ($rid !== '' && $rid !== '0') {
            return $rid;
        }
        $emp = is_array($row['employee'] ?? null) ? $row['employee'] : [];
        return trim((string)($emp['id'] ?? ''));
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function procedureFromRow(array $row): ?array
    {
        $schedId = trim((string)($row['id'] ?? ''));
        $start = SqnsFields::tsFromDatetime((string)($row['datetime'] ?? ''));
        if ($start < 1 || $schedId === '') {
            return null;
        }
        $svc = '';
        $summ = (float)($row['totalCost'] ?? $row['totalPrice'] ?? 0);
        foreach ((array)($row['services'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $svc = trim((string)($item['id'] ?? ''));
            $summ = (float)($item['paySum'] ?? $item['price'] ?? $summ);
            break;
        }
        $pcode = trim((string)($row['clientId'] ?? ''));
        $dcode = self::resourceId($row);
        $out = [
            'external_id' => 'visit-' . $schedId,
            'dtstart' => $start,
            'dtend' => $start + 1800,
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
