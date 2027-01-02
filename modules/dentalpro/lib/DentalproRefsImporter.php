<?php
declare(strict_types=1);

/** Pull doctors (map-only), services and branches. */
final class DentalproRefsImporter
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
            'branches' => 0,
            'sample_errors' => [],
        ];
        if (!DentalproConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            DentalproSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!DentalproConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            DentalproSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!DentalproImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            DentalproSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        DentalproSyncContext::begin('dentalpro');
        try {
            $services = [];
            $price = DentalproApiClient::rows('getServices');
            if (!$price['ok']) {
                $stats['error'] = (string)($price['error'] ?? 'services failed');
                DentalproSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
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
            $apply = DentalproImportHub::apply([
                'external_batch_id' => 'dentalpro-refs-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'services' => $services,
            ]);
            $stats['services'] = count($services);
            if (empty($apply['ok']) && !empty($apply['error'])) {
                $stats['sample_errors'][] = (string)$apply['error'];
            }

            $docs = DentalproApiClient::rows('getDoctors');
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

            $branches = DentalproApiClient::rows('getBranches');
            if (!empty($branches['ok'])) {
                $stats['branches'] = count($branches['rows']);
            }

            $stats['ok'] = true;
            DentalproSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            DentalproSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            DentalproSyncContext::end();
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
        $mapped = DentalproIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(DentalproFields::fullName($row));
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
            DentalproIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }

    public static function resolveBranchId(): int
    {
        $configured = DentalproConfig::branchId();
        if ($configured > 0) {
            return $configured;
        }
        $branches = DentalproApiClient::rows('getBranches');
        if (!empty($branches['ok']) && $branches['rows'] !== []) {
            return (int)($branches['rows'][0]['id'] ?? 0);
        }
        return 0;
    }
}
