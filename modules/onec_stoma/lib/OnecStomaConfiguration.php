<?php
declare(strict_types=1);

/**
 * 1C configuration plugin "1C:Medicine. Dentistry".
 *
 * DRAFT. OData object names follow usual 1C naming and have not been checked against a real `$metadata`.
 * Pull stays on the hub OData pipeline. Push uses the official HTTP booking API (`/hs/api/v1/`).
 */
final class OnecStomaConfiguration implements OnecConfiguration, OnecWritable
{
    public function id(): string
    {
        return 'onec_stoma';
    }

    public function labelKey(): string
    {
        return 'onec_stoma.module.name';
    }

    public function draft(): bool
    {
        return true;
    }

    public function sniff(array $entitySets): bool
    {
        foreach (['Catalog_Пациенты', 'Document_Прием'] as $set) {
            if (!in_array($set, $entitySets, true)) {
                return false;
            }
        }
        // BIT.UMC uses the same draft names; dentistry is recognised by its own staff catalogue.
        return in_array('Catalog_Сотрудники', $entitySets, true) && !in_array('Catalog_Врачи', $entitySets, true);
    }

    public function usesHttpApi(): bool
    {
        return true;
    }

    public function entities(): array
    {
        $deletion = ['src' => 'DeletionMark', 'class' => 'internal', 'pseudo' => 'keep'];

        return [
            'doctor' => [
                'sink' => 'staff', 'set' => 'Catalog_Сотрудники', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'full', 'refresh_hours' => 24],
                'fields' => [
                    'name' => ['src' => 'Description', 'class' => 'personal', 'pseudo' => 'drop', 'optin' => 'keep_staff_names'],
                    'deletion_mark' => $deletion,
                ],
            ],
            'service' => [
                'sink' => 'service', 'set' => 'Catalog_Номенклатура', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'full', 'refresh_hours' => 24],
                'fields' => [
                    'name' => ['src' => 'Description', 'class' => 'public', 'pseudo' => 'keep'],
                    'price' => ['src' => 'Цена', 'class' => 'public', 'pseudo' => 'keep'],
                    'time_sec' => ['src' => 'ДлительностьСек', 'class' => 'internal', 'pseudo' => 'keep'],
                    'deletion_mark' => $deletion,
                ],
            ],
            'patient' => [
                'sink' => 'client', 'set' => 'Catalog_Пациенты', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'full', 'refresh_hours' => 24],
                'fields' => [
                    'name' => ['src' => 'Description', 'class' => 'personal', 'pseudo' => 'drop'],
                    'phone' => ['src' => 'Телефон', 'class' => 'personal', 'pseudo' => 'input'],
                    'birthday' => ['src' => 'ДатаРождения', 'class' => 'personal', 'pseudo' => 'input'],
                    'gender' => ['src' => 'Пол', 'class' => 'internal', 'pseudo' => 'keep'],
                    'deletion_mark' => $deletion,
                    'address' => ['src' => 'Адрес', 'class' => 'personal', 'pseudo' => 'drop', 'default' => false],
                    'passport' => ['src' => 'Паспорт', 'class' => 'personal', 'pseudo' => 'drop', 'default' => false],
                    'diagnosis' => ['src' => 'Диагноз', 'class' => 'health', 'pseudo' => 'drop', 'default' => false],
                ],
            ],
            'visit' => [
                'sink' => 'procedure', 'set' => 'Document_Прием', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'datetime', 'field' => 'Date'],
                'fields' => [
                    'date_start' => ['src' => 'Date', 'class' => 'internal', 'pseudo' => 'keep'],
                    'duration' => ['src' => 'ДлительностьСек', 'class' => 'internal', 'pseudo' => 'keep'],
                    'amount' => ['src' => 'СуммаДокумента', 'class' => 'financial', 'pseudo' => 'keep'],
                    'patient_ref' => ['src' => 'Пациент_Key', 'class' => 'internal', 'pseudo' => 'keep'],
                    'doctor_ref' => ['src' => 'Сотрудник_Key', 'class' => 'internal', 'pseudo' => 'keep'],
                    'service_ref' => ['src' => 'Номенклатура_Key', 'class' => 'internal', 'pseudo' => 'keep'],
                    'posted' => ['src' => 'Posted', 'class' => 'internal', 'pseudo' => 'keep'],
                    'deletion_mark' => $deletion,
                    'complaint' => ['src' => 'Жалобы', 'class' => 'health', 'pseudo' => 'drop', 'default' => false],
                ],
            ],
        ];
    }

    public function map(string $entity, array $f): ?array
    {
        $ext = trim((string)($f['external_id'] ?? ''));
        if ($ext === '') {
            return null;
        }
        $enabled = OnecValue::bool($f['deletion_mark'] ?? false) ? 0 : 1;

        switch ($entity) {
            case 'patient':
                $row = ['external_id' => $ext, 'enabled' => $enabled];
                foreach (['name', 'phone'] as $k) {
                    if (isset($f[$k]) && $f[$k] !== '') {
                        $row[$k] = (string)$f[$k];
                    }
                }
                if (OnecValue::date($f['birthday'] ?? null) !== null) {
                    $row['birthday'] = OnecValue::date($f['birthday']);
                }
                $g = OnecValue::gender($f['gender'] ?? '');
                if ($g !== null) {
                    $row['gender'] = $g;
                }

                return $row;

            case 'doctor':
                $row = ['external_id' => $ext, 'enabled' => $enabled];
                if (isset($f['name']) && $f['name'] !== '') {
                    $row['name'] = (string)$f['name'];
                }

                return $row;

            case 'service':
                $name = trim((string)($f['name'] ?? ''));

                return $name === '' ? null : [
                    'external_id' => $ext, 'name' => $name, 'price' => OnecValue::amount($f['price'] ?? 0),
                    'time_sec' => max(0, (int)($f['time_sec'] ?? 0)), 'enabled' => $enabled,
                ];

            case 'visit':
                if (!OnecValue::bool($f['posted'] ?? false) || $enabled === 0) {
                    return null;
                }
                $start = OnecValue::ts($f['date_start'] ?? null);
                if ($start < 1) {
                    return null;
                }
                $dur = max(0, (int)($f['duration'] ?? 0));

                return [
                    'external_id' => $ext, 'dtstart' => $start, 'dtend' => $start + ($dur > 0 ? $dur : 3600),
                    'summ' => OnecValue::amount($f['amount'] ?? 0),
                    'client_external_id' => (string)($f['patient_ref'] ?? ''),
                    'staff_external_id' => (string)($f['doctor_ref'] ?? ''),
                    'service_external_id' => (string)($f['service_ref'] ?? ''),
                ];
        }

        return null;
    }

    public function fixtures(): array
    {
        $guid = static fn (string $n): string => sprintf('10000000-0000-4000-8000-%012d', (int)$n);
        $patients = [];
        foreach ([1 => ['Тестов Тест Тестович', '+7 (999) 000-00-11', '1982-04-15T00:00:00', 'Мужской'], 2 => ['Образцова Анна Ивановна', '+7 (999) 000-00-12', '1993-08-02T00:00:00', 'Женский']] as $n => $p) {
            $patients[] = [
                'Ref_Key' => $guid((string)$n), 'DeletionMark' => false, 'Description' => $p[0], 'Телефон' => $p[1],
                'ДатаРождения' => $p[2], 'Пол' => $p[3], 'Адрес' => 'г. Вымышленск, ул. Тестовая, 2', 'Паспорт' => '00 00 000001',
                'Диагноз' => 'вымышленный диагноз',
            ];
        }
        $doctors = [
            ['Ref_Key' => $guid('101'), 'DeletionMark' => false, 'Description' => 'Стоматолог Иван Сергеевич'],
            ['Ref_Key' => $guid('102'), 'DeletionMark' => false, 'Description' => 'Гигиенист Мария Павловна'],
        ];
        $services = [
            ['Ref_Key' => $guid('201'), 'DeletionMark' => false, 'Description' => 'Осмотр', 'Цена' => 1500, 'ДлительностьСек' => 1800],
            ['Ref_Key' => $guid('202'), 'DeletionMark' => false, 'Description' => 'Гигиена', 'Цена' => 4500, 'ДлительностьСек' => 3600],
        ];
        $visits = [];
        for ($i = 1; $i <= 4; $i++) {
            $visits[] = [
                'Ref_Key' => $guid((string)(300 + $i)), 'DeletionMark' => false, 'Posted' => $i !== 4,
                'Date' => sprintf('2026-06-%02dT11:%02d:00', $i, $i * 5),
                'ДлительностьСек' => 1800, 'СуммаДокумента' => 1500 + 1500 * ($i % 2),
                'Пациент_Key' => $guid((string)(1 + $i % 2)), 'Сотрудник_Key' => $guid((string)(101 + $i % 2)),
                'Номенклатура_Key' => $guid((string)(201 + $i % 2)), 'Жалобы' => 'вымышленные жалобы',
            ];
        }

        return [
            'Catalog_Пациенты' => $patients, 'Catalog_Сотрудники' => $doctors, 'Catalog_Номенклатура' => $services,
            'Document_Прием' => $visits,
        ];
    }

    public function push(array $conn, OnecWriteTransport $io, string $entity, int $localId, string $op, array $payload): array
    {
        $fail = static fn (string $e): array => ['ok' => false, 'ext_id' => '', 'error' => $e];
        $clinic = trim((string)($conn['clinic_id'] ?? ''));
        if ($clinic === '') {
            $clinic = 'mock';
        }
        if ($entity === 'client') {
            return $this->pushClient($conn, $io, $clinic, $localId, $payload, $fail);
        }
        if ($op === 'delete') {
            $mapped = ImportIdMapRepository::findExtId('onec', (string)$conn['code'], 'procedure', $localId) ?? '';
            if ($mapped === '') {
                return ['ok' => true, 'ext_id' => '', 'error' => ''];
            }
            $token = $this->userToken($conn, $io, $clinic, (int)($payload['id_user'] ?? 0), $payload);
            if ($token === '') {
                return $fail('usertoken_required');
            }
            $r = $io->http('DELETE', '/hs/api/v1/cancel_record/' . rawurlencode($clinic) . '/?record_id=' . rawurlencode($mapped), [
                'Accept: application/json', 'usertoken: ' . $token,
            ], '');

            return !empty($r['ok']) ? ['ok' => true, 'ext_id' => $mapped, 'error' => ''] : $fail((string)$r['error']);
        }

        return $this->pushVisit($conn, $io, $clinic, $localId, $op, $payload, $fail);
    }

    /**
     * @param array<string,mixed> $conn
     * @param array<string,mixed> $payload
     * @param callable(string):array{ok:bool,ext_id:string,error:string} $fail
     * @return array{ok:bool,ext_id:string,error:string}
     */
    private function pushClient(array $conn, OnecWriteTransport $io, string $clinic, int $localId, array $payload, callable $fail): array
    {
        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $phone = preg_replace('/\D+/', '', (string)($fields['phone'] ?? '')) ?? '';
        if ($phone === '') {
            return $fail('nophone');
        }
        $body = [
            'name' => (string)($fields['pname'] ?? $fields['name'] ?? ''),
            'surname' => (string)($fields['surname'] ?? ''),
            'patronymic' => (string)($fields['patronymic'] ?? ''),
            'phone' => $phone,
            'email' => (string)($fields['mail'] ?? ''),
            'sex' => self::sex($fields['gender'] ?? null),
            'clinic_id' => $clinic === 'mock' ? '' : $clinic,
        ];
        $bday = trim((string)($fields['birthday'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $bday) === 1) {
            $body['birth_date'] = substr($bday, 0, 10);
        }
        $mapped = ImportIdMapRepository::findExtId('onec', (string)$conn['code'], 'client', $localId) ?? '';
        $headers = ['Accept: application/json', 'Content-Type: application/json'];
        if ($mapped !== '') {
            $body['id'] = $mapped;
            $r = $io->http('PUT', '/hs/api/v1/client/' . rawurlencode($clinic) . '/', $headers, (string)json_encode($body, JSON_UNESCAPED_UNICODE));
        } else {
            $r = $io->http('POST', '/hs/api/v1/client/' . rawurlencode($clinic) . '/', $headers, (string)json_encode($body, JSON_UNESCAPED_UNICODE));
        }
        if (empty($r['ok'])) {
            return $fail((string)$r['error']);
        }
        $id = self::jsonId((string)$r['body'], $mapped);

        return ['ok' => true, 'ext_id' => $id, 'error' => ''];
    }

    /**
     * @param array<string,mixed> $conn
     * @param array<string,mixed> $payload
     * @param callable(string):array{ok:bool,ext_id:string,error:string} $fail
     * @return array{ok:bool,ext_id:string,error:string}
     */
    private function pushVisit(array $conn, OnecWriteTransport $io, string $clinic, int $localId, string $op, array $payload, callable $fail): array
    {
        $dtStart = (int)($payload['dtstart'] ?? 0);
        if ($dtStart < 1) {
            return $fail('dtstart_required');
        }
        $tenant = (string)$conn['code'];
        $staffLocal = (int)($payload['id_operator'] ?? 0);
        $clientLocal = (int)($payload['id_user'] ?? 0);
        $doctor = $staffLocal > 0 ? (ImportIdMapRepository::findExtId('onec', $tenant, 'staff', $staffLocal) ?? '') : '';
        if ($doctor === '') {
            return $fail('doctor_not_mapped');
        }
        $patient = $clientLocal > 0 ? (ImportIdMapRepository::findExtId('onec', $tenant, 'client', $clientLocal) ?? '') : '';
        if ($patient === '' && $clientLocal > 0) {
            $ensured = $this->ensureClient($conn, $io, $clinic, $clientLocal);
            if (empty($ensured['ok'])) {
                return $ensured;
            }
            $patient = (string)$ensured['ext_id'];
        }
        $goodLocal = (int)($payload['id_good'] ?? 0);
        $service = $goodLocal > 0 ? (ImportIdMapRepository::findExtId('onec', $tenant, 'service', $goodLocal) ?? '') : '';
        if ($service === '') {
            $service = self::firstMappedService($tenant);
        }
        if ($service === '') {
            return $fail('service_not_mapped');
        }
        $token = $this->userToken($conn, $io, $clinic, $clientLocal, $payload);
        if ($token === '') {
            return $fail('usertoken_required');
        }
        $mapped = ImportIdMapRepository::findExtId('onec', $tenant, 'procedure', $localId) ?? '';
        $when = date('Ymd\THi', $dtStart);
        $headers = ['Accept: application/json', 'Content-Type: application/json', 'usertoken: ' . $token];
        if ($mapped !== '' && $op !== 'create') {
            $r = $io->http(
                'PUT',
                '/hs/api/v1/change_record/' . rawurlencode($clinic) . '/?datetime=' . rawurlencode($when) . '&record_id=' . rawurlencode($mapped),
                $headers,
                ''
            );

            return !empty($r['ok']) ? ['ok' => true, 'ext_id' => $mapped, 'error' => ''] : $fail((string)$r['error']);
        }
        $body = [
            'record_array' => [[
                'datetime' => $when,
                'service_id' => $service,
                'staff_id' => $doctor,
            ]],
            'comment' => trim((string)($payload['descr'] ?? '')),
        ];
        $r = $io->http('POST', '/hs/api/v1/book_record/' . rawurlencode($clinic) . '/', $headers, (string)json_encode($body, JSON_UNESCAPED_UNICODE));
        if (empty($r['ok'])) {
            return $fail((string)$r['error']);
        }
        $id = self::jsonId((string)$r['body'], '');
        unset($patient);

        return ['ok' => true, 'ext_id' => $id, 'error' => ''];
    }

    /**
     * @param array<string,mixed> $conn
     * @return array{ok:bool,ext_id:string,error:string}
     */
    private function ensureClient(array $conn, OnecWriteTransport $io, string $clinic, int $localId): array
    {
        if (!class_exists('ClientsRepository', false)) {
            return ['ok' => false, 'ext_id' => '', 'error' => 'clients_required'];
        }
        $row = ClientsRepository::find($localId);
        if ($row === null) {
            return ['ok' => false, 'ext_id' => '', 'error' => 'client_missing'];
        }

        return $this->pushClient($conn, $io, $clinic, $localId, ['fields' => [
            'phone' => (string)($row['tel'] ?? ''),
            'name' => (string)($row['name'] ?? ''),
            'surname' => (string)($row['surname'] ?? ''),
            'pname' => (string)($row['pname'] ?? ''),
            'patronymic' => (string)($row['patronymic'] ?? ''),
            'mail' => (string)($row['mail'] ?? ''),
            'birthday' => (string)($row['birthday'] ?? ''),
            'gender' => $row['gender'] ?? null,
        ]], static fn (string $e): array => ['ok' => false, 'ext_id' => '', 'error' => $e]);
    }

    /**
     * @param array<string,mixed> $conn
     * @param array<string,mixed> $payload
     */
    private function userToken(array $conn, OnecWriteTransport $io, string $clinic, int $clientLocal, array $payload): string
    {
        if (($conn['transport'] ?? '') === 'mock') {
            return 'mock-user-token';
        }
        $key = OnecConnectionsRepository::apiToken((int)$conn['id']);
        if ($key === '' || $clientLocal < 1 || !class_exists('ClientsRepository', false)) {
            return '';
        }
        $row = ClientsRepository::find($clientLocal);
        if ($row === null) {
            return '';
        }
        $phone = preg_replace('/\D+/', '', (string)($row['tel'] ?? $payload['phone'] ?? '')) ?? '';
        $name = (string)($row['pname'] ?? '');
        $last = (string)($row['surname'] ?? '');
        $second = (string)($row['patronymic'] ?? '');
        $email = (string)($row['mail'] ?? '');
        $bday = '';
        $raw = trim((string)($row['birthday'] ?? ''));
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m) === 1) {
            $bday = $m[3] . '.' . $m[2] . '.' . $m[1];
        }
        $sex = self::sex($row['gender'] ?? null);
        $sexStr = $sex === 0 ? '' : (string)$sex;
        $plain = 'birthday;' . $bday . ';email;' . $email . ';last_name;' . $last . ';name;' . $name
            . ';phone;' . $phone . ';second_name;' . $second . ';sex;' . $sexStr . ';key;' . $key;
        $body = [
            'name' => $name, 'second_name' => $second, 'last_name' => $last, 'phone' => $phone,
            'email' => $email, 'sex' => $sexStr, 'birthday' => $bday, 'sign' => hash('sha256', $plain),
        ];
        $r = $io->http('POST', '/hs/api/v1/private_auth/' . rawurlencode($clinic) . '/', [
            'Accept: application/json', 'Content-Type: application/json',
        ], (string)json_encode($body, JSON_UNESCAPED_UNICODE));
        if (empty($r['ok'])) {
            return '';
        }
        $j = json_decode((string)$r['body'], true);
        $params = is_array($j['Parameters'] ?? null) ? $j['Parameters'] : [];

        return trim((string)($params['UserToken'] ?? ''));
    }

    private static function firstMappedService(string $tenant): string
    {
        if ($tenant === '' || !ImportIdMapRepository::tableReady()) {
            return '';
        }
        $st = Database::pdo()->prepare(
            "SELECT EXT_ID FROM base_import_id_map WHERE SOURCE = 'onec' AND TENANT = ? AND ENTITY = 'service' ORDER BY LOCAL_ID ASC LIMIT 1"
        );
        $st->execute([$tenant]);
        $v = $st->fetchColumn();

        return $v === false ? '' : trim((string)$v);
    }

    /** @param mixed $g */
    private static function sex($g): int
    {
        if ($g === 1 || $g === '1') {
            return 1;
        }
        if ($g === 0 || $g === '0') {
            return 2;
        }

        return 0;
    }

    private static function jsonId(string $body, string $fallback): string
    {
        $j = json_decode($body, true);
        if (!is_array($j)) {
            return $fallback;
        }
        $p = is_array($j['Parameters'] ?? null) ? $j['Parameters'] : $j;
        foreach (['record_id', 'id', 'UserToken'] as $k) {
            $v = trim((string)($p[$k] ?? ''));
            if ($v !== '' && $k !== 'UserToken') {
                return $v;
            }
        }

        return $fallback;
    }
}
