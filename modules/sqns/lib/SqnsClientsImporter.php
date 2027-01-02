<?php
declare(strict_types=1);

/** Pull clients; identity fields follow data_scope. Phone is required. */
final class SqnsClientsImporter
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
            'scope' => SqnsConfig::effectiveScope(),
            'sample_errors' => [],
        ];
        if (!SqnsConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            SqnsSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!SqnsConfig::apiReady() || !SqnsImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            SqnsSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }

        SqnsSyncContext::begin('sqns');
        try {
            $query = [];
            $cursor = SqnsSyncStateRepository::cursor('import_clients');
            if ($cursor !== '' && !$dryRun && ctype_digit($cursor)) {
                $query['modificate'] = $cursor;
            }
            $res = SqnsApiClient::listAll('api/v2/client', $query);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'clients failed');
                SqnsSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $clients = [];
            $keepIdentity = SqnsConfig::keepIdentity();
            foreach ($res['rows'] as $row) {
                $stats['fetched']++;
                $row = SqnsFields::stripSensitive($row, $keepIdentity);
                $built = self::clientPayload($row, $keepIdentity);
                if ($built === null) {
                    $pcode = trim((string)($row['id'] ?? ''));
                    $stats['nophone']++;
                    $stats['errors']++;
                    if (count($stats['sample_errors']) < 8) {
                        $stats['sample_errors'][] = 'id ' . $pcode . ': phone required';
                    }
                    continue;
                }
                $clients[] = $built;
            }

            $apply = SqnsImportHub::apply([
                'external_batch_id' => 'sqns-clients-' . date('YmdHis'),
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
            $nextCursor = $dryRun ? $cursor : (string)time();
            SqnsSyncStateRepository::mark(
                'import_clients',
                !empty($stats['ok']),
                (string)($stats['error'] ?? ''),
                $stats,
                $nextCursor
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            SqnsSyncStateRepository::mark('import_clients', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            SqnsSyncContext::end();
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    public static function clientPayload(array $row, bool $keepIdentity): ?array
    {
        $pcode = trim((string)($row['id'] ?? ''));
        $phoneRaw = trim((string)($row['phone'] ?? ''));
        $norm = $phoneRaw !== '' && class_exists('ImportPhone', false) ? ImportPhone::normalize($phoneRaw) : null;
        if ($pcode === '' || $norm === null) {
            return null;
        }
        $last = trim((string)($row['lastname'] ?? ''));
        $first = trim((string)($row['firstname'] ?? ''));
        $mid = trim((string)($row['patronymic'] ?? ''));
        $name = SqnsFields::fullName($row);
        $bdate = SqnsFields::toYmd((string)($row['birthDate'] ?? ''));
        $gender = SqnsFields::gender($row['sex'] ?? null);
        $client = [
            'external_id' => $pcode,
            'phone' => $norm,
            'name' => $name !== '' ? $name : $norm,
            'surname' => $last,
            'pname' => $first,
            'patronymic' => $mid,
            'mail' => trim((string)($row['email'] ?? '')),
            'birthday' => $bdate !== '' ? $bdate : null,
        ];
        if ($gender !== null) {
            $client['gender'] = $gender;
        }
        if ($keepIdentity) {
            $id = SqnsFields::identityOf($row);
            if ($id['serie'] !== '') {
                $client['passport_serie'] = $id['serie'];
            }
            if ($id['number'] !== '') {
                $client['passport_number'] = $id['number'];
            }
            if ($id['issued_by'] !== '') {
                $client['passport_issued_by'] = $id['issued_by'];
            }
            if ($id['issued_at'] !== '') {
                $client['passport_issued_at'] = $id['issued_at'];
            }
            if ($id['address'] !== '') {
                $client['address_fact'] = $id['address'];
                $client['address_passport'] = $id['address'];
            }
        }
        return $client;
    }
}
