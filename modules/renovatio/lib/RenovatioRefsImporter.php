<?php
declare(strict_types=1);

/** Pull doctors (map-only), services and clinics. */
final class RenovatioRefsImporter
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
            'sample_errors' => [],
        ];
        if (!RenovatioConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            RenovatioSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!RenovatioConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            RenovatioSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!RenovatioImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            RenovatioSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        RenovatioSyncContext::begin('renovatio');
        try {
            $services = [];
            $price = RenovatioApiClient::rows('getServices');
            if (!$price['ok']) {
                $stats['error'] = (string)($price['error'] ?? 'services failed');
                RenovatioSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($price['rows'] as $row) {
                if (!empty($row['is_deleted']) || !empty($row['deleted'])) {
                    continue;
                }
                $sid = trim((string)($row['id'] ?? ''));
                $name = trim((string)($row['title'] ?? $row['name'] ?? ''));
                if ($sid === '' || $name === '') {
                    continue;
                }
                $services[] = [
                    'external_id' => $sid,
                    'name' => $name,
                    'price' => (float)($row['price'] ?? $row['cost'] ?? 0),
                ];
            }
            $apply = RenovatioImportHub::apply([
                'external_batch_id' => 'renovatio-refs-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'services' => $services,
            ]);
            $stats['services'] = count($services);
            if (empty($apply['ok']) && !empty($apply['error'])) {
                $stats['sample_errors'][] = (string)$apply['error'];
            }

            $docs = RenovatioApiClient::rows('getUsers');
            if (!$docs['ok']) {
                $stats['sample_errors'][] = (string)($docs['error'] ?? 'doctors failed');
            } else {
                foreach ($docs['rows'] as $row) {
                    if (!empty($row['is_deleted']) || !empty($row['deleted'])) {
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

            $clinics = RenovatioApiClient::rows('getClinics');
            if (!empty($clinics['ok'])) {
                $stats['clinics'] = count($clinics['rows']);
            }

            $stats['ok'] = true;
            RenovatioSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            RenovatioSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            RenovatioSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return 'linked'|'skipped'
     */
    public static function linkDoctor(array $row, bool $dryRun): string
    {
        $extId = trim((string)($row['id'] ?? $row['user_id'] ?? ''));
        if ($extId === '' || $extId === '0') {
            return 'skipped';
        }
        $mapped = RenovatioIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(RenovatioFields::fullName($row));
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
            RenovatioIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }

    public static function resolveClinicId(): int
    {
        $configured = RenovatioConfig::clinicId();
        if ($configured > 0) {
            return $configured;
        }
        $clinics = RenovatioApiClient::rows('getClinics');
        if (!empty($clinics['ok']) && $clinics['rows'] !== []) {
            return (int)($clinics['rows'][0]['id'] ?? 0);
        }
        return 0;
    }
}
