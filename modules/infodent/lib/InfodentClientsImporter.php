<?php
declare(strict_types=1);

/** Pull CLIENTS_CHANGE_LIST per filial, apply via ImportApply, then ACCEPT. */
final class InfodentClientsImporter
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
            'identity_kept' => 0,
            'identity_skipped' => 0,
            'sample_errors' => [],
        ];
        if (!InfodentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            InfodentSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!InfodentConfig::apiReady() || !InfodentImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            InfodentSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }

        InfodentSyncContext::begin('infodent');
        try {
            $filials = InfodentApiClient::filialRows();
            $ids = [];
            foreach ($filials as $row) {
                $fid = (int)($row['FILIAL'] ?? 0);
                if ($fid > 0) {
                    $ids[$fid] = true;
                }
            }
            if ($ids === []) {
                $ids[1] = true;
            }
            $clients = [];
            $identityRows = [];
            $acceptByFilial = [];
            foreach (array_keys($ids) as $fid) {
                for ($page = 0; $page < 50; $page++) {
                    $res = InfodentApiClient::call('CLIENTS_CHANGE_LIST', [], $fid);
                    if (!$res['ok']) {
                        $stats['error'] = (string)($res['error'] ?? 'CLIENTS_CHANGE_LIST failed');
                        InfodentSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                        return $stats;
                    }
                    $batchIds = [];
                    foreach ($res['rows'] as $row) {
                        $stats['fetched']++;
                        $changeId = trim((string)($row['CHANGEID'] ?? ''));
                        if ($changeId !== '') {
                            $batchIds[] = $changeId;
                        }
                        $op = (int)($row['CHANGEOP'] ?? 0);
                        if ($op === 2) {
                            $stats['skipped']++;
                            continue;
                        }
                        $pcode = trim((string)($row['PCODE'] ?? ''));
                        $phone = (string)($row['PPHONE'] ?? $row['PHONE'] ?? '');
                        $norm = ImportPhone::normalize($phone);
                        if ($pcode === '' || $norm === null) {
                            $stats['nophone']++;
                            $stats['errors']++;
                            if (count($stats['sample_errors']) < 8) {
                                $stats['sample_errors'][] = 'PCODE ' . $pcode . ': phone required';
                            }
                            continue;
                        }
                        $last = trim((string)($row['LASTNAME'] ?? ''));
                        $first = trim((string)($row['FIRSTNAME'] ?? ''));
                        $mid = trim((string)($row['MIDNAME'] ?? ''));
                        $name = trim($last . ' ' . $first . ' ' . $mid);
                        $bdate = InfodentXml::ymdToDate((string)($row['BDATE'] ?? ''));
                        $client = [
                            'external_id' => $pcode,
                            'phone' => $norm,
                            'name' => $name !== '' ? $name : $norm,
                            'surname' => $last,
                            'pname' => $first,
                            'patronymic' => $mid,
                            'mail' => (string)($row['EMAIL'] ?? ''),
                            'birthday' => $bdate !== '' ? $bdate : null,
                        ];
                        if (InfodentConfig::keepIdentity()) {
                            $info = InfodentApiClient::clientInfo($pcode, $fid);
                            foreach ($info as $ik => $iv) {
                                if (!isset($row[$ik]) || trim((string)$row[$ik]) === '') {
                                    $row[$ik] = (string)$iv;
                                }
                            }
                            $client = array_merge($client, InfodentRecordsWriter::identityPayload($row));
                            $identityRows[$pcode] = $row;
                        }
                        $clients[] = $client;
                    }
                    if ($batchIds !== []) {
                        $acceptByFilial[$fid] = array_merge($acceptByFilial[$fid] ?? [], $batchIds);
                    }
                    if (count($res['rows']) < 100) {
                        break;
                    }
                    if ($dryRun) {
                        break;
                    }
                    InfodentApiClient::accept('CLIENTS_CHANGE_ACCEPT', $batchIds, $fid);
                }
            }

            $apply = InfodentImportHub::apply([
                'external_batch_id' => 'infodent-clients-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)),
                'dry_run' => $dryRun,
                'clients' => $clients,
            ]);
            $stats['created'] = (int)($apply['created'] ?? 0);
            $stats['updated'] = (int)($apply['updated'] ?? 0);
            $stats['skipped'] += (int)($apply['skipped'] ?? 0);
            $stats['errors'] += (int)($apply['errors'] ?? 0);
            if (InfodentConfig::keepIdentity()) {
                foreach ($identityRows as $pcode => $src) {
                    $localId = InfodentIdMapRepository::findLocalId('client', (string)$pcode) ?? 0;
                    if ($localId < 1 && $dryRun) {
                        $stats['identity_kept']++;
                        continue;
                    }
                    $w = InfodentRecordsWriter::writeIdentityExtras($localId, $src, $dryRun);
                    if (!empty($w['snils']) || !empty($w['workplace'])) {
                        $stats['identity_kept']++;
                    }
                    $stats['identity_skipped'] += (int)($w['skipped'] ?? 0);
                }
            }
            if (!$dryRun) {
                foreach ($acceptByFilial as $fid => $cids) {
                    InfodentApiClient::accept('CLIENTS_CHANGE_ACCEPT', $cids, (int)$fid);
                }
            }
            $stats['ok'] = empty($apply['error']) || $stats['created'] > 0 || $stats['updated'] > 0 || $dryRun;
            if (!empty($apply['error']) && empty($stats['error'])) {
                $stats['error'] = (string)$apply['error'];
            }
            InfodentSyncStateRepository::mark('import_clients', !empty($stats['ok']), (string)($stats['error'] ?? ''), $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            InfodentSyncStateRepository::mark('import_clients', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            InfodentSyncContext::end();
        }
    }
}
