<?php
declare(strict_types=1);

/** Pull patients; identity fields follow data_scope. Phone is required. */
final class MedeskClientsImporter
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
            'scope' => MedeskConfig::effectiveScope(),
            'via' => '',
            'sample_errors' => [],
        ];
        if (!MedeskConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            MedeskSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!MedeskConfig::apiReady() || !MedeskImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            MedeskSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }

        MedeskSyncContext::begin('medesk');
        try {
            $rows = [];
            $listed = MedeskApiClient::rows('getPatients');
            if (!empty($listed['ok']) && $listed['rows'] !== []) {
                $rows = $listed['rows'];
                $stats['via'] = 'getPatients';
            } else {
                $walked = self::patientsFromAppointments();
                if (empty($walked['ok'])) {
                    $stats['error'] = (string)($walked['error'] ?? $listed['error'] ?? 'clients failed');
                    MedeskSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                    return $stats;
                }
                $rows = $walked['rows'];
                $stats['via'] = 'getRecords+getPatient';
            }

            $clients = [];
            $keepIdentity = MedeskConfig::keepIdentity();
            foreach ($rows as $row) {
                $stats['fetched']++;
                if (!empty($row['is_deleted']) || !empty($row['deleted'])) {
                    $stats['skipped']++;
                    continue;
                }
                $row = MedeskFields::stripSensitive($row, $keepIdentity);
                $built = self::clientPayload($row, $keepIdentity);
                if ($built === null) {
                    $pcode = trim((string)($row['patient_id'] ?? $row['id'] ?? ''));
                    $stats['nophone']++;
                    $stats['errors']++;
                    if (count($stats['sample_errors']) < 8) {
                        $stats['sample_errors'][] = 'id ' . $pcode . ': phone required';
                    }
                    continue;
                }
                $clients[] = $built;
            }

            $apply = MedeskImportHub::apply([
                'external_batch_id' => 'medesk-clients-' . date('YmdHis'),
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
            $cursor = MedeskSyncStateRepository::cursor('import_clients');
            $nextCursor = $dryRun ? $cursor : date('Y-m-d H:i:s');
            MedeskSyncStateRepository::mark(
                'import_clients',
                !empty($stats['ok']),
                (string)($stats['error'] ?? ''),
                $stats,
                $nextCursor
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            MedeskSyncStateRepository::mark('import_clients', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            MedeskSyncContext::end();
        }
    }

    /**
     * If getPatients is empty, walk recent schedule records, then fetch each card.
     *
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    private static function patientsFromAppointments(): array
    {
        $from = MedeskFields::toDmy(date('Y-m-d', strtotime('-90 days')));
        $to = MedeskFields::toDmy(date('Y-m-d', strtotime('+60 days')));
        $visits = MedeskApiClient::rows('getRecords', [
            'date_from' => $from,
            'date_to' => $to,
        ]);
        if (empty($visits['ok'])) {
            return ['ok' => false, 'rows' => [], 'error' => (string)($visits['error'] ?? 'records failed')];
        }
        $ids = [];
        foreach ($visits['rows'] as $row) {
            $pid = MedeskFields::patientId($row);
            if ($pid !== '') {
                $ids[$pid] = true;
            }
        }
        $rows = [];
        foreach (array_keys($ids) as $pid) {
            $one = MedeskApiClient::method('getPatient', ['patient_id' => $pid]);
            if (empty($one['ok'])) {
                continue;
            }
            $data = $one['data'] ?? null;
            if (is_array($data) && !array_is_list($data)) {
                $rows[] = $data;
            } elseif (is_array($data)) {
                foreach (MedeskApiClient::asRows($data) as $row) {
                    $rows[] = $row;
                }
            }
        }
        return ['ok' => true, 'rows' => $rows];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    public static function clientPayload(array $row, bool $keepIdentity): ?array
    {
        $pcode = trim((string)($row['patient_id'] ?? $row['id'] ?? ''));
        $phoneRaw = MedeskFields::phoneOf($row);
        $norm = $phoneRaw !== '' && class_exists('ImportPhone', false) ? ImportPhone::normalize($phoneRaw) : null;
        if ($pcode === '' || $norm === null) {
            return null;
        }
        $last = trim((string)($row['last_name'] ?? $row['surname'] ?? $row['lastname'] ?? ''));
        $first = trim((string)($row['first_name'] ?? $row['firstname'] ?? ''));
        $mid = trim((string)($row['third_name'] ?? $row['patronymic'] ?? $row['middle_name'] ?? ''));
        $name = MedeskFields::fullName($row);
        $bdate = MedeskFields::toYmd((string)($row['birth_date'] ?? $row['date_of_birth'] ?? ''));
        $gender = MedeskFields::gender($row['gender'] ?? null);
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
            $id = MedeskFields::identityOf($row);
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
