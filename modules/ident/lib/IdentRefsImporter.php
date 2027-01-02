<?php
declare(strict_types=1);

/** Last PostTimeTable: doctors (map-only) and branches. Services are not in the official HTTP objects. */
final class IdentRefsImporter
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
        if (!IdentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            IdentSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!IdentConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            IdentSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!IdentImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            IdentSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        IdentSyncContext::begin('ident');
        try {
            $docs = IdentApiClient::doctors();
            if (!$docs['ok']) {
                $stats['error'] = (string)($docs['error'] ?? 'doctors failed');
                IdentSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
                return $stats;
            }
            foreach ($docs['rows'] as $row) {
                $r = self::linkDoctor($row, $dryRun);
                if ($r === 'linked') {
                    $stats['employees_linked']++;
                } else {
                    $stats['employees_skipped']++;
                }
            }

            $branches = IdentApiClient::branches();
            if (!empty($branches['ok'])) {
                $stats['branches'] = count($branches['rows']);
            }

            $stats['ok'] = true;
            IdentSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            IdentSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            IdentSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return 'linked'|'skipped'
     */
    public static function linkDoctor(array $row, bool $dryRun): string
    {
        $extId = trim((string)($row['Id'] ?? $row['id'] ?? ''));
        if ($extId === '' || $extId === '0') {
            return 'skipped';
        }
        $mapped = IdentIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(trim((string)($row['Name'] ?? $row['name'] ?? '')));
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
            IdentIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }

    public static function resolveBranchId(): int
    {
        $configured = IdentConfig::branchId();
        if ($configured > 0) {
            return $configured;
        }
        $branches = IdentApiClient::branches();
        if (!empty($branches['ok']) && $branches['rows'] !== []) {
            return (int)($branches['rows'][0]['Id'] ?? $branches['rows'][0]['id'] ?? 0);
        }
        return 0;
    }
}
