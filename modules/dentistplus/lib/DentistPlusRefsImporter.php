<?php
declare(strict_types=1);

/** Pull doctors (map-only), services, branches and visit statuses. */
final class DentistPlusRefsImporter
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
            'statuses' => 0,
            'sample_errors' => [],
        ];
        if (!DentistPlusConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            DentistPlusSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!DentistPlusConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            DentistPlusSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!DentistPlusImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            DentistPlusSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        DentistPlusSyncContext::begin('dentistplus');
        try {
            $services = [];
            $price = DentistPlusApiClient::listAll('services');
            if (!$price['ok']) {
                $stats['error'] = (string)($price['error'] ?? 'services failed');
                DentistPlusSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($price['rows'] as $row) {
                if (!empty($row['deleted'])) {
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
                    'price' => (float)($row['price'] ?? 0),
                ];
            }
            $apply = DentistPlusImportHub::apply([
                'external_batch_id' => 'dentistplus-refs-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'services' => $services,
            ]);
            $stats['services'] = count($services);
            if (empty($apply['ok']) && !empty($apply['error'])) {
                $stats['sample_errors'][] = (string)$apply['error'];
            }

            $docs = DentistPlusApiClient::listAll('doctors');
            if (!$docs['ok']) {
                $stats['sample_errors'][] = (string)($docs['error'] ?? 'doctors failed');
            } else {
                foreach ($docs['rows'] as $row) {
                    if (!empty($row['deleted'])) {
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

            $branches = DentistPlusApiClient::listAll('branches');
            if (!empty($branches['ok'])) {
                $stats['branches'] = count($branches['rows']);
            }
            $statuses = DentistPlusApiClient::getRows('record_statuses');
            if (!empty($statuses['ok'])) {
                $stats['statuses'] = count($statuses['rows']);
            }

            $stats['ok'] = true;
            DentistPlusSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            DentistPlusSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            DentistPlusSyncContext::end();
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
        $mapped = DentistPlusIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(DentistPlusFields::fullName($row));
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
            DentistPlusIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }

    public static function resolveBranchId(): int
    {
        $configured = DentistPlusConfig::branchId();
        if ($configured > 0) {
            return $configured;
        }
        $branches = DentistPlusApiClient::list('branches', [], 1, 10);
        if (!empty($branches['ok']) && $branches['rows'] !== []) {
            return (int)($branches['rows'][0]['id'] ?? 0);
        }
        return 0;
    }

    public static function resolveStatusId(): int
    {
        $configured = DentistPlusConfig::statusId();
        if ($configured > 0) {
            return $configured;
        }
        $statuses = DentistPlusApiClient::getRows('record_statuses');
        if (!empty($statuses['ok']) && $statuses['rows'] !== []) {
            return (int)($statuses['rows'][0]['id'] ?? 0);
        }
        return 0;
    }
}
