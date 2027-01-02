<?php
declare(strict_types=1);

/** Pull users (map-only), price list, clinics, appointment types and sources. */
final class MedodsRefsImporter
{
    /**
     * @return array<string,mixed>
     */
    public static function run(bool $dryRun = false): array
    {
        $stats = [
            'ok' => false,
            'dry_run' => $dryRun,
            'employees_linked' => 0,
            'employees_skipped' => 0,
            'services' => 0,
            'clinics' => 0,
            'types' => 0,
            'sources' => 0,
            'sample_errors' => [],
        ];
        if (!MedodsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedodsSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedodsConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            MedodsSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!MedodsImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            MedodsSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        MedodsSyncContext::begin('medods');
        try {
            $services = [];
            $price = MedodsApiClient::listAll('entry_types');
            if (!$price['ok']) {
                $stats['error'] = (string)($price['error'] ?? 'entry_types failed');
                MedodsSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($price['rows'] as $row) {
                if (!empty($row['archived'])) {
                    continue;
                }
                $sid = trim((string)($row['id'] ?? ''));
                $name = trim((string)($row['title'] ?? ''));
                if ($sid === '' || $name === '') {
                    continue;
                }
                $services[] = [
                    'external_id' => $sid,
                    'name' => $name,
                    'price' => MedodsFields::servicePrice($row),
                ];
            }
            $apply = MedodsImportHub::apply([
                'external_batch_id' => 'medods-refs-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'services' => $services,
            ]);
            $stats['services'] = count($services);
            if (empty($apply['ok']) && !empty($apply['error'])) {
                $stats['sample_errors'][] = (string)$apply['error'];
            }

            $docs = MedodsApiClient::listAll('users');
            if (!$docs['ok']) {
                $stats['sample_errors'][] = (string)($docs['error'] ?? 'users failed');
            } else {
                foreach ($docs['rows'] as $row) {
                    if (array_key_exists('hasAppointment', $row) && empty($row['hasAppointment'])) {
                        $stats['employees_skipped']++;
                        continue;
                    }
                    $r = self::linkDoctor($row, $dryRun);
                    if ($r === 'linked') {
                        $stats['employees_linked']++;
                    } else {
                        $stats['employees_skipped']++;
                    }
                }
            }

            $clinics = MedodsApiClient::listAll('clinics');
            if (!empty($clinics['ok'])) {
                $stats['clinics'] = count($clinics['rows']);
            }
            $types = MedodsApiClient::listAll('appointments/types');
            if (!empty($types['ok'])) {
                $stats['types'] = count($types['rows']);
            }
            $sources = MedodsApiClient::listAll('appointments/sources');
            if (!empty($sources['ok'])) {
                $stats['sources'] = count($sources['rows']);
            }

            $stats['ok'] = true;
            MedodsSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            MedodsSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            MedodsSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return 'linked'|'skipped'
     */
    public static function linkDoctor(array $row, bool $dryRun): string
    {
        $extId = trim((string)($row['id'] ?? ''));
        if ($extId === '' || $extId === '0') {
            return 'skipped';
        }
        $mapped = MedodsIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(MedodsFields::fullName($row));
        $localId = 0;
        if ($name !== '' && class_exists('UsersRepository', false)) {
            foreach (UsersRepository::listEnabledStaff() as $u) {
                if (mb_strtolower(trim((string)($u['name'] ?? ''))) === $name) {
                    $localId = (int)$u['id'];
                    break;
                }
            }
        }
        if ($localId < 1) {
            return 'skipped';
        }
        if (!$dryRun) {
            MedodsIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }
}
