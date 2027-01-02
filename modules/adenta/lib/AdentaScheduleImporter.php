<?php
declare(strict_types=1);

/**
 * Visit web-scripts → base_events.
 * Official macros: visit number, date, total, doctor, patient FIO, phone.
 * Diagnosis is dropped (no clinical scope).
 */
final class AdentaScheduleImporter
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
            'sample_errors' => [],
        ];
        if (!AdentaConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            AdentaSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!AdentaConfig::apiReady() || !AdentaImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            AdentaSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            AdentaSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }

        AdentaSyncContext::begin('adenta');
        try {
            $res = AdentaApiClient::visits();
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'visits failed');
                AdentaSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($res['rows'] as $row) {
                $stats['fetched']++;
                try {
                    $r = self::applyRow($row, $dryRun);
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
            $stats['ok'] = true;
            AdentaSyncStateRepository::mark('import_schedule', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            AdentaSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            AdentaSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return 'created'|'updated'|'deleted'|'skipped'
     */
    private static function applyRow(array $row, bool $dryRun): string
    {
        $schedId = trim((string)($row['id'] ?? ''));
        if ($schedId === '') {
            return 'skipped';
        }
        $cancelled = !empty($row['deleted']) || (int)($row['action'] ?? 1) === 3;
        if ($cancelled) {
            $local = AdentaIdMapRepository::findLocalId('appointment', $schedId);
            if ($local !== null && $local > 0 && !$dryRun && EventsRepository::find($local) !== null) {
                EventsRepository::delete($local);
            }
            return $local !== null ? 'deleted' : 'skipped';
        }

        $start = AdentaFields::tsFromDatetime((string)($row['date'] ?? ''));
        if ($start < 1) {
            return 'skipped';
        }
        $end = $start + 1800;

        $dcode = trim((string)($row['doctor'] ?? ''));
        $idOperator = $dcode !== '' ? (AdentaIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = AdentaConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = trim((string)($row['patient_id'] ?? ''));
        $idUser = $pcode !== '' ? (AdentaIdMapRepository::findLocalId('client', $pcode) ?? 0) : 0;
        $name = trim((string)($row['name'] ?? ''));
        $phone = trim((string)($row['phone'] ?? ''));
        if ($idUser > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($idUser);
            if ($c !== null) {
                $name = (string)($c['name'] ?? $name);
                $phone = (string)($c['tel'] ?? $phone);
            }
        }
        if ($name === '') {
            $name = 'Adenta #' . $schedId;
        }

        $data = [
            'id_operator' => $idOperator,
            'id_user' => $idUser,
            'dtstart' => $start,
            'dtend' => $end,
            'descr' => 'Adenta visit ' . $schedId,
            'phone' => $phone,
            'name' => $name,
            'is_block' => 0,
            'items' => [],
            'id_branch' => 0,
        ];

        $mapped = AdentaIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        AdentaIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }
}
