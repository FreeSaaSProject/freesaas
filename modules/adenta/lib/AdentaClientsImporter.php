<?php
declare(strict_types=1);

/** Pull patient cards received from Adenta web-scripts. Phone is required. */
final class AdentaClientsImporter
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
            'scope' => AdentaConfig::effectiveScope(),
            'via' => 'hook',
            'sample_errors' => [],
        ];
        if (!AdentaConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            AdentaSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!AdentaConfig::apiReady() || !AdentaImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            AdentaSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }

        AdentaSyncContext::begin('adenta');
        try {
            $listed = AdentaApiClient::patients();
            if (!$listed['ok']) {
                $stats['error'] = (string)($listed['error'] ?? 'patients failed');
                AdentaSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $clients = [];
            foreach ($listed['rows'] as $row) {
                $stats['fetched']++;
                if (!empty($row['deleted']) || (int)($row['action'] ?? 1) === 3) {
                    $stats['skipped']++;
                    continue;
                }
                $built = self::clientPayload($row);
                if ($built === null) {
                    $stats['nophone']++;
                    $stats['errors']++;
                    if (count($stats['sample_errors']) < 8) {
                        $stats['sample_errors'][] = 'id ' . (string)($row['id'] ?? '') . ': phone required';
                    }
                    continue;
                }
                $clients[] = $built;
            }
            $apply = AdentaImportHub::apply([
                'external_batch_id' => 'adenta-clients-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'clients' => $clients,
            ]);
            $stats['created'] = (int)($apply['created'] ?? 0);
            $stats['updated'] = (int)($apply['updated'] ?? 0);
            $stats['skipped'] += (int)($apply['skipped'] ?? 0);
            $stats['errors'] += (int)($apply['errors'] ?? 0);
            $stats['ok'] = empty($apply['error']) || $stats['created'] > 0 || $stats['updated'] > 0 || $dryRun;
            if (!empty($apply['error']) && empty($stats['error'])) {
                $stats['error'] = (string)$apply['error'];
            }
            AdentaSyncStateRepository::mark('import_clients', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            AdentaSyncStateRepository::mark('import_clients', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            AdentaSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    public static function clientPayload(array $row): ?array
    {
        $pcode = trim((string)($row['id'] ?? ''));
        $phoneRaw = trim((string)($row['phone'] ?? ''));
        $norm = $phoneRaw !== '' && class_exists('ImportPhone', false) ? ImportPhone::normalize($phoneRaw) : null;
        if ($pcode === '' || $norm === null) {
            return null;
        }
        $name = trim((string)($row['name'] ?? ''));
        return [
            'external_id' => $pcode,
            'phone' => $norm,
            'name' => $name !== '' ? $name : $norm,
            'mail' => trim((string)($row['email'] ?? '')),
        ];
    }
}
