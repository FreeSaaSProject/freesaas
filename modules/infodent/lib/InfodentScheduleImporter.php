<?php
declare(strict_types=1);

/**
 * Pull SCHEDULE_CHANGE_LIST: visits → base_events; TREATRESULTCODE=1 → procedures.
 * Deletes remove the mapped event. Diagnoses stay in the MIS unless keep_clinical=1.
 */
final class InfodentScheduleImporter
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
            'deleted' => 0,
            'skipped' => 0,
            'procedures' => 0,
            'clinical_written' => 0,
            'clinical_skipped' => 0,
            'sample_errors' => [],
        ];
        if (!InfodentConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            InfodentSyncStateRepository::mark('import_schedule', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!InfodentConfig::apiReady() || !InfodentImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            InfodentSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
            return $stats;
        }
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('calendar')
            || !class_exists('EventsRepository', false) || !Database::tableExists('base_events')) {
            $stats['error'] = 'calendar module / base_events required';
            InfodentSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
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
            $procedures = [];
            $cashFromTreat = [];
            $clinical = [];
            $acceptByFilial = [];
            foreach (array_keys($ids) as $fid) {
                for ($page = 0; $page < 50; $page++) {
                    $res = InfodentApiClient::call('SCHEDULE_CHANGE_LIST', [], $fid);
                    if (!$res['ok']) {
                        $stats['error'] = (string)($res['error'] ?? 'SCHEDULE_CHANGE_LIST failed');
                        InfodentSyncStateRepository::mark('import_schedule', false, (string)$stats['error'], $stats);
                        return $stats;
                    }
                    $batchIds = [];
                    foreach ($res['rows'] as $row) {
                        $stats['fetched']++;
                        $changeId = trim((string)($row['CHANGEID'] ?? ''));
                        if ($changeId !== '') {
                            $batchIds[] = $changeId;
                        }
                        try {
                            $r = self::applyRow($row, $dryRun, $procedures, $cashFromTreat, $clinical);
                            if (isset($stats[$r])) {
                                $stats[$r]++;
                            }
                        } catch (Throwable $e) {
                            $stats['skipped']++;
                            if (count($stats['sample_errors']) < 8) {
                                $stats['sample_errors'][] = $e->getMessage();
                            }
                        }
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
                    InfodentApiClient::accept('SCHEDULE_CHANGE_ACCEPT', $batchIds, $fid);
                }
            }

            if ($procedures !== []) {
                $apply = InfodentImportHub::apply([
                    'external_batch_id' => 'infodent-treats-' . date('YmdHis') . '-' . bin2hex(random_bytes(3)),
                    'dry_run' => $dryRun,
                    'procedures' => $procedures,
                ]);
                $stats['procedures'] = (int)($apply['created'] ?? 0) + (int)($apply['skipped'] ?? 0);
                if (!empty($apply['error']) && count($stats['sample_errors']) < 8) {
                    $stats['sample_errors'][] = (string)$apply['error'];
                }
            }

            if (InfodentConfig::keepClinical() && $clinical !== []) {
                $cw = InfodentRecordsWriter::writeClinicalBatch($clinical, $dryRun);
                $stats['clinical_written'] = (int)($cw['written'] ?? 0);
                $stats['clinical_skipped'] = (int)($cw['skipped'] ?? 0);
            }

            if (!$dryRun) {
                foreach ($acceptByFilial as $fid => $cids) {
                    InfodentApiClient::accept('SCHEDULE_CHANGE_ACCEPT', $cids, (int)$fid);
                }
            }
            $stats['ok'] = true;
            InfodentSyncStateRepository::mark('import_schedule', true, '', $stats);
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            InfodentSyncStateRepository::mark('import_schedule', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            InfodentSyncContext::end();
        }
    }

    /**
     * @param array<string,string> $row
     * @param list<array<string,mixed>> $procedures
     * @param list<array<string,mixed>> $cashFromTreat
     * @param list<array<string,mixed>> $clinical
     * @return 'created'|'updated'|'deleted'|'skipped'
     */
    private static function applyRow(array $row, bool $dryRun, array &$procedures, array &$cashFromTreat, array &$clinical): string
    {
        $op = (int)($row['CHANGEOP'] ?? 0);
        $schedId = trim((string)($row['SCHEDID'] ?? $row['EMID'] ?? ''));
        $treatCode = trim((string)($row['TREATCODE'] ?? ''));
        $treatResult = (string)($row['TREATRESULTCODE'] ?? '');

        if (InfodentConfig::keepClinical()) {
            $diagnosis = InfodentRecordsWriter::diagnosisFromRow($row);
            $protocol = trim((string)($row['PROTOCOL'] ?? ''));
            if ($diagnosis !== '' || $protocol !== '') {
                $clinical[] = [
                    'pcode' => trim((string)($row['PCODE'] ?? '')),
                    'schedid' => trim((string)($row['SCHEDID'] ?? $row['EMID'] ?? '')),
                    'treatcode' => $treatCode,
                    'diagnosis' => $diagnosis,
                    'protocol' => $protocol,
                ];
            }
        }

        if ($treatCode !== '' && $treatResult === '1') {
            $proc = self::procedureFromRow($row, $treatCode);
            if ($proc !== null) {
                $procedures[] = $proc;
            }
            $amount = (float)($row['AMOUNTCL_DISC'] ?? $row['AMOUNTCL'] ?? 0);
            if ($amount > 0) {
                $cashFromTreat[] = ['treatcode' => $treatCode, 'amount' => $amount];
            }
        }

        if ($op === 2) {
            if ($schedId === '') {
                return 'skipped';
            }
            $local = InfodentIdMapRepository::findLocalId('appointment', $schedId);
            if ($local !== null && $local > 0 && !$dryRun) {
                if (EventsRepository::find($local) !== null) {
                    EventsRepository::delete($local);
                }
            }
            return $local !== null ? 'deleted' : 'skipped';
        }

        if ($schedId === '' || $schedId === '0') {
            return $treatCode !== '' ? 'skipped' : 'skipped';
        }

        $start = InfodentXml::tsFromParts(
            (string)($row['WORKDATE'] ?? ''),
            (int)($row['BHOUR'] ?? 0),
            (int)($row['BMIN'] ?? 0)
        );
        $end = InfodentXml::tsFromParts(
            (string)($row['WORKDATE'] ?? ''),
            (int)($row['FHOUR'] ?? 0),
            (int)($row['FMIN'] ?? 0)
        );
        if ($start < 1) {
            return 'skipped';
        }
        if ($end <= $start) {
            $end = $start + 1800;
        }

        $dcode = trim((string)($row['DCODE'] ?? ''));
        $idOperator = $dcode !== '' ? (InfodentIdMapRepository::findLocalId('staff', $dcode) ?? 0) : 0;
        if ($idOperator < 1) {
            $idOperator = InfodentConfig::defaultOperatorId();
        }
        if ($idOperator < 1) {
            return 'skipped';
        }

        $pcode = trim((string)($row['PCODE'] ?? ''));
        $idUser = 0;
        if ($pcode !== '' && $pcode !== '-1') {
            $idUser = InfodentIdMapRepository::findLocalId('client', $pcode) ?? 0;
        }

        $branchExt = trim((string)($row['FILIAL'] ?? ''));
        $idBranch = 0;
        if ($branchExt !== '' && Config::moduleEnabled('branches')) {
            $idBranch = InfodentIdMapRepository::findLocalId('filial', $branchExt) ?? 0;
        }

        $name = '';
        $phone = '';
        if ($idUser > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($idUser);
            if ($c !== null) {
                $name = (string)($c['name'] ?? '');
                $phone = (string)($c['tel'] ?? '');
            }
        }
        if ($name === '') {
            $name = trim((string)($row['DNAME'] ?? '')) !== ''
                ? ('Infodent #' . $schedId)
                : ('Infodent #' . $schedId);
        }

        $data = [
            'id_operator' => $idOperator,
            'id_user' => $idUser,
            'dtstart' => $start,
            'dtend' => $end,
            'descr' => trim((string)($row['ANOTE'] ?? '')),
            'phone' => $phone,
            'name' => $name,
            'is_block' => 0,
            'items' => [],
            'id_branch' => $idBranch,
        ];

        $mapped = InfodentIdMapRepository::findLocalId('appointment', $schedId);
        $existing = $mapped !== null ? EventsRepository::find($mapped) : null;
        if ($dryRun) {
            return $existing !== null ? 'updated' : 'created';
        }
        if ($existing !== null) {
            EventsRepository::update((int)$existing['id'], $data);
            return 'updated';
        }
        $localId = EventsRepository::create($data);
        InfodentIdMapRepository::upsert('appointment', $schedId, $localId);
        return 'created';
    }

    /**
     * @param array<string,string> $row
     * @return array<string,mixed>|null
     */
    private static function procedureFromRow(array $row, string $treatCode): ?array
    {
        $pcode = trim((string)($row['PCODE'] ?? ''));
        $dcode = trim((string)($row['DCODE'] ?? ''));
        $schid = trim((string)($row['SCHID'] ?? ''));
        $start = InfodentXml::tsFromParts(
            (string)($row['WORKDATE'] ?? ''),
            (int)($row['BHOUR'] ?? 0),
            (int)($row['BMIN'] ?? 0)
        );
        $end = InfodentXml::tsFromParts(
            (string)($row['WORKDATE'] ?? ''),
            (int)($row['FHOUR'] ?? 0),
            (int)($row['FMIN'] ?? 0)
        );
        if ($start < 1) {
            return null;
        }
        $out = [
            'external_id' => $treatCode,
            'dtstart' => $start,
            'dtend' => $end > $start ? $end : $start + 1800,
            'summ' => (float)($row['AMOUNTCL_DISC'] ?? $row['AMOUNTCL'] ?? 0),
        ];
        if ($pcode !== '' && $pcode !== '-1') {
            $out['client_external_id'] = $pcode;
        }
        if ($dcode !== '') {
            $out['staff_external_id'] = $dcode;
        }
        if ($schid !== '') {
            $out['service_external_id'] = $schid;
        }
        $branchExt = trim((string)($row['FILIAL'] ?? ''));
        if ($branchExt !== '') {
            $localBranch = InfodentIdMapRepository::findLocalId('filial', $branchExt);
            if ($localBranch !== null) {
                $out['id_branch'] = $localBranch;
            }
        }
        return $out;
    }
}
