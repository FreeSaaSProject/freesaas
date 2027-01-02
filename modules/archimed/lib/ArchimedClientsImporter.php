<?php
declare(strict_types=1);

/** Pull medcards; fields[] follow data_scope. Phone is required. */
final class ArchimedClientsImporter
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
            'scope' => ArchimedConfig::effectiveScope(),
            'identity_kept' => 0,
            'identity_skipped' => 0,
            'sample_errors' => [],
        ];
        if (!ArchimedConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            ArchimedSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!ArchimedConfig::apiReady() || !ArchimedImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            ArchimedSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }

        ArchimedSyncContext::begin('archimed');
        try {
            $query = [];
            $cursor = ArchimedSyncStateRepository::cursor('import_clients');
            if ($cursor !== '' && !$dryRun) {
                $query['filters[0][field]'] = 'changedate';
                $query['filters[0][value]'] = $cursor;
                $query['filters[0][co]'] = '>=';
            }
            $res = ArchimedApiClient::listAll('medcards', ArchimedFields::medcards(), $query);
            if (!$res['ok']) {
                $stats['error'] = (string)($res['error'] ?? 'medcards failed');
                ArchimedSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                return $stats;
            }
            $clients = [];
            $identityRows = [];
            $maxChanged = $cursor;
            foreach ($res['rows'] as $row) {
                $stats['fetched']++;
                $changed = trim((string)($row['changedate'] ?? ''));
                if ($changed !== '' && ($maxChanged === '' || strcmp($changed, $maxChanged) > 0)) {
                    $maxChanged = $changed;
                }
                $pcode = trim((string)($row['id'] ?? ''));
                $contacts = ArchimedFields::contactsOf($row);
                $norm = ImportPhone::normalize($contacts['phone']);
                if ($pcode === '' || $norm === null) {
                    $stats['nophone']++;
                    $stats['errors']++;
                    if (count($stats['sample_errors']) < 8) {
                        $stats['sample_errors'][] = 'id ' . $pcode . ': phone required';
                    }
                    continue;
                }
                $last = trim((string)($row['last_name'] ?? ''));
                $first = trim((string)($row['first_name'] ?? ''));
                $mid = trim((string)($row['middle_name'] ?? ''));
                $name = trim($last . ' ' . $first . ' ' . $mid);
                $bdate = ArchimedFields::dmyToYmd((string)($row['birthdate'] ?? ''));
                $gender = ArchimedFields::gender($row['gendertype'] ?? null);
                $client = [
                    'external_id' => $pcode,
                    'phone' => $norm,
                    'name' => $name !== '' ? $name : $norm,
                    'surname' => $last,
                    'pname' => $first,
                    'patronymic' => $mid,
                    'mail' => $contacts['mail'],
                    'birthday' => $bdate !== '' ? $bdate : null,
                ];
                if ($gender !== null) {
                    $client['gender'] = $gender;
                }
                if (ArchimedConfig::keepIdentity()) {
                    $client = array_merge($client, ArchimedRecordsWriter::identityPayload($row));
                    $identityRows[$pcode] = $row;
                }
                $clients[] = $client;
            }

            $apply = ArchimedImportHub::apply([
                'external_batch_id' => 'archimed-clients-' . date('YmdHis'),
                'dry_run' => $dryRun,
                'clients' => $clients,
            ]);
            $stats['created'] = (int)($apply['created'] ?? 0);
            $stats['updated'] = (int)($apply['updated'] ?? 0);
            $stats['skipped'] += (int)($apply['skipped'] ?? 0);
            $stats['errors'] += (int)($apply['errors'] ?? 0);
            if (ArchimedConfig::keepIdentity()) {
                foreach ($identityRows as $pcode => $src) {
                    $localId = ArchimedIdMapRepository::findLocalId('client', (string)$pcode) ?? 0;
                    if ($localId < 1 && $dryRun) {
                        $stats['identity_kept']++;
                        continue;
                    }
                    $w = ArchimedRecordsWriter::writeIdentityExtras($localId, $src, $dryRun);
                    if (!empty($w['snils']) || !empty($w['workplace'])) {
                        $stats['identity_kept']++;
                    }
                    $stats['identity_skipped'] += (int)($w['skipped'] ?? 0);
                    foreach ($w['journal'] as $msg) {
                        if (count($stats['sample_errors']) < 8) {
                            $stats['sample_errors'][] = $msg;
                        }
                    }
                }
            }
            $stats['ok'] = empty($apply['error']) || $stats['created'] > 0 || $stats['updated'] > 0 || $dryRun;
            if (!empty($apply['error']) && empty($stats['error'])) {
                $stats['error'] = (string)$apply['error'];
            }
            ArchimedSyncStateRepository::mark(
                'import_clients',
                !empty($stats['ok']),
                (string)($stats['error'] ?? ''),
                $stats,
                $dryRun ? $cursor : $maxChanged
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            ArchimedSyncStateRepository::mark('import_clients', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            ArchimedSyncContext::end();
        }
    }
}
