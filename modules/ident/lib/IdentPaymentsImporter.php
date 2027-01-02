<?php
declare(strict_types=1);

/** Official IDENT HTTP has no payment export. */
final class IdentPaymentsImporter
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
            'skipped' => 0,
            'errors' => 0,
            'message' => 'official IDENT HTTP has no payment export',
        ];
        if (!IdentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            IdentSyncStateRepository::mark('import_payments', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!IdentImportHub::boot()) {
            $stats['error'] = 'import module / id map required';
            IdentSyncStateRepository::mark('import_payments', false, (string)$stats['error'], $stats);
            return $stats;
        }
        $stats['ok'] = true;
        IdentSyncStateRepository::mark('import_payments', true, '', $stats);
        return $stats;
    }
}
