<?php
declare(strict_types=1);

/** Pull employees (map-only), services and booking resources. */
final class SqnsRefsImporter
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
            'resources' => 0,
            'sample_errors' => [],
        ];
        if (!SqnsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            SqnsSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!SqnsConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            SqnsSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!SqnsImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            SqnsSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        SqnsSyncContext::begin('sqns');
        try {
            $services = [];
            $price = SqnsApiClient::listAll('api/v2/service');
            if (!$price['ok']) {
                $stats['error'] = (string)($price['error'] ?? 'services failed');
                SqnsSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($price['rows'] as $row) {
                $sid = trim((string)($row['id'] ?? ''));
                $name = trim((string)($row['title'] ?? $row['name'] ?? ''));
                if ($sid === '' || $name === '') {
                    continue;
                }
                $services[] = [
                    'external_id' => $sid,
                    'name' => $name,
                    'price' => SqnsFields::servicePrice($row),
                ];
            }
            $apply = SqnsImportHub::apply([
                'external_batch_id' => 'sqns-refs-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'services' => $services,
            ]);
            $stats['services'] = count($services);
            if (empty($apply['ok']) && !empty($apply['error'])) {
                $stats['sample_errors'][] = (string)$apply['error'];
            }

            $docs = SqnsApiClient::listAll('api/v2/employee');
            if (!$docs['ok']) {
                $stats['sample_errors'][] = (string)($docs['error'] ?? 'employees failed');
            } else {
                foreach ($docs['rows'] as $row) {
                    if (!empty($row['isDeleted']) || !empty($row['isFired'])) {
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

            $resources = SqnsApiClient::list('api/v2/resource', [], 1, 100);
            if (!empty($resources['ok'])) {
                $stats['resources'] = count($resources['rows']);
                if (!$dryRun) {
                    foreach ($resources['rows'] as $row) {
                        $rid = trim((string)($row['id'] ?? ''));
                        if ($rid === '') {
                            continue;
                        }
                        $mapped = SqnsIdMapRepository::findLocalId('staff', $rid);
                        if ($mapped !== null && $mapped > 0) {
                            SqnsIdMapRepository::upsert('resource', $rid, $mapped);
                        }
                    }
                }
            }

            $stats['ok'] = true;
            SqnsSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            SqnsSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            SqnsSyncContext::end();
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
        $mapped = SqnsIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(SqnsFields::fullName($row));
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
            SqnsIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }
}
