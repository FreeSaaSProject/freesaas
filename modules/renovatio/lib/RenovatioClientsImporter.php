<?php
declare(strict_types=1);

/** Pull patients; identity fields follow data_scope. Phone is required. */
final class RenovatioClientsImporter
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
            'scope' => RenovatioConfig::effectiveScope(),
            'via' => '',
            'sample_errors' => [],
        ];
        if (!RenovatioConfig::pullEnabled()) {
            $stats['error'] = 'pull disabled';
            RenovatioSyncStateRepository::mark('import_clients', false, 'pull disabled', $stats);
            return $stats;
        }
        if (!RenovatioConfig::apiReady() || !RenovatioImportHub::boot()) {
            $stats['error'] = 'api/schema not ready';
            RenovatioSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
            return $stats;
        }

        RenovatioSyncContext::begin('renovatio');
        try {
            $rows = [];
            $listed = RenovatioApiClient::rows('getPatients');
            if (!empty($listed['ok']) && $listed['rows'] !== []) {
                $rows = $listed['rows'];
                $stats['via'] = 'getPatients';
            } else {
                $walked = self::patientsFromAppointments();
                if (empty($walked['ok'])) {
                    $stats['error'] = (string)($walked['error'] ?? $listed['error'] ?? 'clients failed');
                    RenovatioSyncStateRepository::mark('import_clients', false, (string)$stats['error'], $stats);
                    return $stats;
                }
                $rows = $walked['rows'];
                $stats['via'] = 'getAppointments+getPatient';
            }

            $clients = [];
            $keepIdentity = RenovatioConfig::keepIdentity();
            foreach ($rows as $row) {
                $stats['fetched']++;
                if (!empty($row['is_deleted']) || !empty($row['deleted'])) {
                    $stats['skipped']++;
                    continue;
                }
                $row = RenovatioFields::stripSensitive($row, $keepIdentity);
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

            $apply = RenovatioImportHub::apply([
                'external_batch_id' => 'renovatio-clients-' . date('YmdHis'),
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
            $cursor = RenovatioSyncStateRepository::cursor('import_clients');
            $nextCursor = $dryRun ? $cursor : date('Y-m-d H:i:s');
            RenovatioSyncStateRepository::mark(
                'import_clients',
                !empty($stats['ok']),
                (string)($stats['error'] ?? ''),
                $stats,
                $nextCursor
            );
            return $stats;
        } catch (Throwable $e) {
            $stats['error'] = $e->getMessage();
            RenovatioSyncStateRepository::mark('import_clients', false, $e->getMessage(), $stats);
            return $stats;
        } finally {
            RenovatioSyncContext::end();
        }
    }

    /**
     * Public docs list getPatient by id, not a card dump. Walk recent visits, then fetch each card.
     *
     * @return array{ok:bool,rows:list<array<string,mixed>>,error?:string}
     */
    private static function patientsFromAppointments(): array
    {
        $from = RenovatioFields::toDmy(date('Y-m-d', strtotime('-90 days')));
        $to = RenovatioFields::toDmy(date('Y-m-d', strtotime('+60 days')));
        $visits = RenovatioApiClient::rows('getAppointments', [
            'date_from' => $from,
            'date_to' => $to,
        ], true);
        if (empty($visits['ok'])) {
            $visits = RenovatioApiClient::rows('getAppointments', [
                'date_from' => $from,
                'date_to' => $to,
            ]);
        }
        if (empty($visits['ok'])) {
            return ['ok' => false, 'rows' => [], 'error' => (string)($visits['error'] ?? 'appointments failed')];
        }
        $ids = [];
        foreach ($visits['rows'] as $row) {
            $pid = RenovatioFields::patientId($row);
            if ($pid !== '') {
                $ids[$pid] = true;
            }
        }
        $rows = [];
        foreach (array_keys($ids) as $pid) {
            $one = RenovatioApiClient::method('getPatient', ['patient_id' => $pid]);
            if (empty($one['ok'])) {
                continue;
            }
            $data = $one['data'] ?? null;
            if (is_array($data) && !array_is_list($data)) {
                $rows[] = $data;
            } elseif (is_array($data)) {
                foreach (RenovatioApiClient::asRows($data) as $row) {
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
        $phoneRaw = RenovatioFields::phoneOf($row);
        $norm = $phoneRaw !== '' && class_exists('ImportPhone', false) ? ImportPhone::normalize($phoneRaw) : null;
        if ($pcode === '' || $norm === null) {
            return null;
        }
        $last = trim((string)($row['last_name'] ?? ''));
        $first = trim((string)($row['first_name'] ?? ''));
        $mid = trim((string)($row['third_name'] ?? ''));
        $name = RenovatioFields::fullName($row);
        $bdate = RenovatioFields::toYmd((string)($row['birth_date'] ?? $row['date_of_birth'] ?? ''));
        $gender = RenovatioFields::gender($row['gender'] ?? null);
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
            $id = RenovatioFields::identityOf($row);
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
