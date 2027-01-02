<?php
declare(strict_types=1);

/** Pull doctors (map-only), services and branches. */
final class MedeskRefsImporter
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
        if (!MedeskConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedeskSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedeskConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            MedeskSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!MedeskImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            MedeskSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        MedeskSyncContext::begin('medesk');
        try {
            $services = [];
            $price = MedeskApiClient::rows('getServices');
            if (!$price['ok']) {
                $stats['error'] = (string)($price['error'] ?? 'services failed');
                MedeskSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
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
            $apply = MedeskImportHub::apply([
                'external_batch_id' => 'medesk-refs-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'services' => $services,
            ]);
            $stats['services'] = count($services);
            if (empty($apply['ok']) && !empty($apply['error'])) {
                $stats['sample_errors'][] = (string)$apply['error'];
            }

            $docs = MedeskApiClient::rows('getDoctors');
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

            $branches = MedeskApiClient::rows('getBranches');
            if (!empty($branches['ok'])) {
                $stats['branches'] = count($branches['rows']);
            }

            $stats['ok'] = true;
            MedeskSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            MedeskSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            MedeskSyncContext::end();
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
        $mapped = MedeskIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(MedeskFields::fullName($row));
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
            MedeskIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }

    public static function resolveBranchId(): int
    {
        $configured = MedeskConfig::branchId();
        if ($configured > 0) {
            return $configured;
        }
        $branches = MedeskApiClient::rows('getBranches');
        if (!empty($branches['ok']) && $branches['rows'] !== []) {
            return (int)($branches['rows'][0]['id'] ?? 0);
        }
        return 0;
    }
}
