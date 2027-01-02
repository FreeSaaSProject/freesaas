<?php
declare(strict_types=1);

/** Pull patients; identity fields follow data_scope. Phone is required. */
final class DentalproClientsImporter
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
            'scope' => DentalproConfig::effectiveScope(),
            'via' => '',
            'sample_errors' => [],
        ];
        if (!DentalproConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            DentalproSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!DentalproConfig::apiReady() || !DentalproImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            DentalproSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }

        DentalproSyncContext::begin('dentalpro');
        try {
            $rows = [];
            $listed = DentalproApiClient::rows('getPatients');
            if (!empty($listed['ok']) && $listed['rows'] !== []) {
                $rows = $listed['rows'];
                $stats['via'] = 'getPatients';
            } else {
                $walked = self::patientsFromAppointments();
                if (empty($walked['ok'])) {
                    $stats['error'] = (string)($walked['error'] ?? $listed['error'] ?? 'clients failed');
                    DentalproSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                    return $stats;
                }
                $rows = $walked['rows'];
                $stats['via'] = 'getRecords+getPatient';
            }

            $clients = [];
            $keepIdentity = DentalproConfig::keepIdentity();
            foreach ($rows as $row) {
                $stats['fetched']++;
                if (!empty($row['is_deleted']) || !empty($row['deleted'])) {
                    $stats['skipped']++;
                    continue;
                }
                $row = DentalproFields::stripSensitive($row, $keepIdentity);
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

            $apply = DentalproImportHub::apply([
                'external_batch_id' => 'dentalpro-clients-' . date('YmdHis'),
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
            $cursor = DentalproSyncStateRepository::cursor('import_clients');
            $nextCursor = $dryRun ? $cursor : date('Y-m-d H:i:s');
            DentalproSyncStateRepository::mark(
                'import_clients',
                !empty($stats['ok']),
                (string)($stats['error'] ?? ''),
                $stats,
                $nextCursor
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            DentalproSyncStateRepository::mark('import_clients', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            DentalproSyncContext::end();
        }
    }

    /**
     * If getPatients is empty, walk recent schedule records, then fetch each card.
     *
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    private static function patientsFromAppointments(): array
    {
        $from = DentalproFields::toDmy(date('Y-m-d', strtotime('-90 days')));
        $to = DentalproFields::toDmy(date('Y-m-d', strtotime('+60 days')));
        $visits = DentalproApiClient::rows('getRecords', [
            'date_from' => $from,
            'date_to' => $to,
        ]);
        if (empty($visits['ok'])) {
            return ['ok' => false, 'rows' => [], 'error' => (string)($visits['error'] ?? 'records failed')];
        }
        $ids = [];
        foreach ($visits['rows'] as $row) {
            $pid = DentalproFields::patientId($row);
            if ($pid !== '') {
                $ids[$pid] = true;
            }
        }
        $rows = [];
        foreach (array_keys($ids) as $pid) {
            $one = DentalproApiClient::method('getPatient', ['patient_id' => $pid]);
            if (empty($one['ok'])) {
                continue;
            }
            $data = $one['data'] ?? null;
            if (is_array($data) && !array_is_list($data)) {
                $rows[] = $data;
            } elseif (is_array($data)) {
                foreach (DentalproApiClient::asRows($data) as $row) {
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
        $phoneRaw = DentalproFields::phoneOf($row);
        $norm = $phoneRaw !== '' && class_exists('ImportPhone', false) ? ImportPhone::normalize($phoneRaw) : null;
        if ($pcode === '' || $norm === null) {
            return null;
        }
        $last = trim((string)($row['last_name'] ?? $row['surname'] ?? $row['lastname'] ?? ''));
        $first = trim((string)($row['first_name'] ?? $row['firstname'] ?? ''));
        $mid = trim((string)($row['third_name'] ?? $row['patronymic'] ?? $row['middle_name'] ?? ''));
        $name = DentalproFields::fullName($row);
        $bdate = DentalproFields::toYmd((string)($row['birth_date'] ?? $row['date_of_birth'] ?? ''));
        $gender = DentalproFields::gender($row['gender'] ?? null);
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
            $id = DentalproFields::identityOf($row);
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
