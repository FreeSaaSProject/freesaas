<?php
declare(strict_types=1);

/**
 * Official IDENT HTTP does not export the patient catalog.
 * GetTickets is outbound (IDENT pulls our requests). Cards stay in IDENT until DBMS or a clinic gateway.
 */
final class IdentClientsImporter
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
            'skipped' => 0,
            'errors' => 0,
            'nophone' => 0,
            'scope' => IdentConfig::effectiveScope(),
            'via' => 'none',
            'message' => 'official IDENT HTTP has no patient catalog',
            'sample_errors' => [],
        ];
        if (!IdentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            IdentSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!IdentConfig::apiReady() || !IdentImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            IdentSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }
        $stats['ok'] = true;
        IdentSyncStateRepository::mark('import_clients', true, '', $stats);
        return $stats;
    }
}
