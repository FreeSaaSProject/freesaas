<?php
declare(strict_types=1);

/** Doctors from visit web-scripts (map-only by full name). Adenta has no branch object in the published macros. */
final class AdentaRefsImporter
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
        if (!AdentaConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            AdentaSyncStateRepository::mark('import_refs', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!AdentaConfig::apiReady()) {
            $stats['error'] = 'api config incomplete';
            AdentaSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!AdentaImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            AdentaSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
            return $stats;
        }

        AdentaSyncContext::begin('adenta');
        try {
            $docs = AdentaApiClient::doctors();
            if (!$docs['ok']) {
                $stats['error'] = (string)($docs['error'] ?? 'doctors failed');
                AdentaSyncStateRepository::mark('import_refs', false, (string)$stats['error'], $stats);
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
            $stats['ok'] = true;
            AdentaSyncStateRepository::mark('import_refs', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            AdentaSyncStateRepository::mark('import_refs', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            AdentaSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return 'linked'|'skipped'
     */
    public static function linkDoctor(array $row, bool $dryRun): string
    {
        $extId = trim((string)($row['id'] ?? $row['name'] ?? ''));
        if ($extId === '') {
            return 'skipped';
        }
        $mapped = AdentaIdMapRepository::findLocalId('staff', $extId);
        if ($mapped !== null && class_exists('UsersRepository', false) && UsersRepository::find($mapped) !== null) {
            return 'linked';
        }
        $name = mb_strtolower(trim((string)($row['name'] ?? $row['Name'] ?? '')));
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
            AdentaIdMapRepository::upsert('staff', $extId, $localId);
        }
        return 'linked';
    }
}
