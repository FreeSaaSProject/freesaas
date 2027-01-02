<?php
declare(strict_types=1);

/**
 * 1C configuration plugin "BIT.UMC" (medical information system on 1C).
 *
 * DRAFT. The object and field names below follow the usual 1C naming and the agreed scope (patients, doctors,
 * services, visits, payments, refunds); they have NOT been checked against a real database. Before relying on the
 * numbers: connect to a test base, compare `$metadata` and a sample with the clinic's own reports, then correct
 * the names in `var/onec/overrides/onec_bit_umc.json` (set / key / cursor_field / field source names) — the
 * overrides can rename what is listed here but can never add a field.
 *
 * Privacy: identifying fields are `pseudo: drop|input`; `default:false` fields (address, passport, SNILS,
 * diagnosis) are listed only to document that they are deliberately never requested.
 */
final class OnecBitUmcConfiguration implements OnecConfiguration, OnecWritable
{
    public function id(): string
    {
        return 'onec_bit_umc';
    }

    public function labelKey(): string
    {
        return 'onec_bit_umc.module.name';
    }

    public function draft(): bool
    {
        return true;
    }

    public function sniff(array $entitySets): bool
    {
        $need = ['Catalog_Пациенты', 'Catalog_Врачи', 'Document_Прием'];
        foreach ($need as $set) {
            if (!in_array($set, $entitySets, true)) {
                return false;
            }
        }

        return true;
    }

    public function entities(): array
    {
        $deletion = ['src' => 'DeletionMark', 'class' => 'internal', 'pseudo' => 'keep'];

        return [
            'doctor' => [
                'sink' => 'staff', 'set' => 'Catalog_Врачи', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'full', 'refresh_hours' => 24],
                'fields' => [
                    'name' => ['src' => 'Description', 'class' => 'personal', 'pseudo' => 'drop', 'optin' => 'keep_staff_names'],
                    'deletion_mark' => $deletion,
                ],
            ],
            'service' => [
                'sink' => 'service', 'set' => 'Catalog_Услуги', 'key' => 'Ref_Key',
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
                    // Documented and never requested:
                    'address' => ['src' => 'Адрес', 'class' => 'personal', 'pseudo' => 'drop', 'default' => false],
                    'passport' => ['src' => 'Паспорт', 'class' => 'personal', 'pseudo' => 'drop', 'default' => false],
                    'snils' => ['src' => 'СНИЛС', 'class' => 'personal', 'pseudo' => 'drop', 'default' => false],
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
                    'doctor_ref' => ['src' => 'Врач_Key', 'class' => 'internal', 'pseudo' => 'keep'],
                    'service_ref' => ['src' => 'Услуга_Key', 'class' => 'internal', 'pseudo' => 'keep'],
                    'posted' => ['src' => 'Posted', 'class' => 'internal', 'pseudo' => 'keep'],
                    'deletion_mark' => $deletion,
                    'complaint' => ['src' => 'Жалобы', 'class' => 'health', 'pseudo' => 'drop', 'default' => false],
                ],
            ],
            'payment' => [
                'sink' => 'cash_move', 'ledger' => 'in', 'set' => 'Document_ОплатаПациента', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'datetime', 'field' => 'Date'],
                'fields' => [
                    'date' => ['src' => 'Date', 'class' => 'internal', 'pseudo' => 'keep'],
                    'amount' => ['src' => 'Сумма', 'class' => 'financial', 'pseudo' => 'keep'],
                    'posted' => ['src' => 'Posted', 'class' => 'internal', 'pseudo' => 'keep'],
                    'deletion_mark' => $deletion,
                ],
            ],
            'refund' => [
                'sink' => 'refund', 'ledger' => 'refund', 'set' => 'Document_ВозвратОплаты', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'datetime', 'field' => 'Date'],
                'fields' => [
                    'date' => ['src' => 'Date', 'class' => 'internal', 'pseudo' => 'keep'],
                    'amount' => ['src' => 'Сумма', 'class' => 'financial', 'pseudo' => 'keep'],
                    'posted' => ['src' => 'Posted', 'class' => 'internal', 'pseudo' => 'keep'],
                    'deletion_mark' => $deletion,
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

            case 'payment':
            case 'refund':
                if (!OnecValue::bool($f['posted'] ?? false) || $enabled === 0) {
                    return null;
                }
                $at = OnecValue::ts($f['date'] ?? null);
                $sum = OnecValue::amount($f['amount'] ?? 0);

                return $at < 1 || $sum <= 0 ? null : ['external_id' => $ext, 'summ' => $sum, 'dt' => $at];
        }

        return null;
    }

    public function fixtures(): array
    {
        $guid = static fn (string $n): string => sprintf('00000000-0000-4000-8000-%012d', (int)$n);
        $patients = [];
        foreach ([1 => ['Тестов Тест Тестович', '+7 (999) 000-00-01', '1980-03-15T00:00:00', 'Мужской'], 2 => ['Образцова Анна Ивановна', '+7 (999) 000-00-02', '1991-11-02T00:00:00', 'Женский'], 3 => ['Пробный Пётр Петрович', '+7 (999) 000-00-03', '1975-07-30T00:00:00', 'Мужской']] as $n => $p) {
            $patients[] = [
                'Ref_Key' => $guid((string)$n), 'DeletionMark' => false, 'Description' => $p[0], 'Телефон' => $p[1],
                'ДатаРождения' => $p[2], 'Пол' => $p[3], 'Адрес' => 'г. Вымышленск, ул. Тестовая, 1', 'Паспорт' => '00 00 000000',
                'СНИЛС' => '000-000-000 00', 'Диагноз' => 'вымышленный диагноз',
            ];
        }
        $doctors = [
            ['Ref_Key' => $guid('101'), 'DeletionMark' => false, 'Description' => 'Врачёв Иван Сергеевич'],
            ['Ref_Key' => $guid('102'), 'DeletionMark' => false, 'Description' => 'Лечебная Мария Павловна'],
        ];
        $services = [
            ['Ref_Key' => $guid('201'), 'DeletionMark' => false, 'Description' => 'Консультация', 'Цена' => 2500, 'ДлительностьСек' => 1800],
            ['Ref_Key' => $guid('202'), 'DeletionMark' => false, 'Description' => 'Процедура', 'Цена' => 4000, 'ДлительностьСек' => 3600],
            ['Ref_Key' => $guid('203'), 'DeletionMark' => false, 'Description' => 'Диагностика', 'Цена' => 6000, 'ДлительностьСек' => 2700],
        ];
        $visits = [];
        $payments = [];
        for ($i = 1; $i <= 6; $i++) {
            $day = sprintf('2026-05-%02dT10:%02d:00', $i, $i * 5);
            $visits[] = [
                'Ref_Key' => $guid((string)(300 + $i)), 'DeletionMark' => false, 'Posted' => $i !== 6, 'Date' => $day,
                'ДлительностьСек' => 1800 + 900 * ($i % 3), 'СуммаДокумента' => 2500 + 1500 * ($i % 3),
                'Пациент_Key' => $guid((string)(1 + $i % 3)), 'Врач_Key' => $guid((string)(101 + $i % 2)), 'Услуга_Key' => $guid((string)(201 + $i % 3)),
                'Жалобы' => 'вымышленные жалобы',
            ];
            if ($i <= 4) {
                $payments[] = ['Ref_Key' => $guid((string)(400 + $i)), 'DeletionMark' => false, 'Posted' => true, 'Date' => $day, 'Сумма' => 2500 + 1500 * ($i % 3)];
            }
        }
        $refunds = [['Ref_Key' => $guid('501'), 'DeletionMark' => false, 'Posted' => true, 'Date' => '2026-05-05T12:00:00', 'Сумма' => 1000]];

        return [
            'Catalog_Пациенты' => $patients, 'Catalog_Врачи' => $doctors, 'Catalog_Услуги' => $services,
            'Document_Прием' => $visits, 'Document_ОплатаПациента' => $payments, 'Document_ВозвратОплаты' => $refunds,
        ];
    }

    public function usesHttpApi(): bool
    {
        return false;
    }

    public function push(array $conn, OnecWriteTransport $io, string $entity, int $localId, string $op, array $payload): array
    {
        $fail = static fn (string $e): array => ['ok' => false, 'ext_id' => '', 'error' => $e];
        $tenant = (string)($conn['code'] ?? '');
        if ($entity === 'client') {
            $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
            $name = trim(implode(' ', array_filter([
                (string)($fields['surname'] ?? ''),
                (string)($fields['pname'] ?? $fields['name'] ?? ''),
                (string)($fields['patronymic'] ?? ''),
            ])));
            $body = [
                'Description' => $name !== '' ? $name : (string)($fields['name'] ?? ''),
                'Телефон' => (string)($fields['phone'] ?? ''),
            ];
            $bday = trim((string)($fields['birthday'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $bday) === 1) {
                $body['ДатаРождения'] = substr($bday, 0, 10) . 'T00:00:00';
            }
            $mapped = ImportIdMapRepository::findExtId('onec', $tenant, 'client', $localId) ?? '';
            $r = $mapped !== '' ? $io->odataPatch('Catalog_Пациенты', $mapped, $body) : $io->odataCreate('Catalog_Пациенты', $body);

            return !empty($r['ok']) ? ['ok' => true, 'ext_id' => (string)$r['id'], 'error' => ''] : $fail((string)$r['error']);
        }
        $mapEntity = 'procedure';
        $mapped = ImportIdMapRepository::findExtId('onec', $tenant, $mapEntity, $localId) ?? '';
        if ($op === 'delete') {
            if ($mapped === '') {
                return ['ok' => true, 'ext_id' => '', 'error' => ''];
            }
            $r = $io->odataDelete('Document_Прием', $mapped);

            return !empty($r['ok']) ? ['ok' => true, 'ext_id' => $mapped, 'error' => ''] : $fail((string)$r['error']);
        }
        $dtStart = (int)($payload['dtstart'] ?? 0);
        if ($dtStart < 1) {
            return $fail('dtstart_required');
        }
        $clientLocal = (int)($payload['id_user'] ?? 0);
        $staffLocal = (int)($payload['id_operator'] ?? 0);
        $patient = $clientLocal > 0 ? (ImportIdMapRepository::findExtId('onec', $tenant, 'client', $clientLocal) ?? '') : '';
        $doctor = $staffLocal > 0 ? (ImportIdMapRepository::findExtId('onec', $tenant, 'staff', $staffLocal) ?? '') : '';
        if ($patient === '') {
            return $fail('patient_not_mapped');
        }
        if ($doctor === '') {
            return $fail('doctor_not_mapped');
        }
        $goodLocal = (int)($payload['id_good'] ?? 0);
        $service = $goodLocal > 0 ? (ImportIdMapRepository::findExtId('onec', $tenant, 'service', $goodLocal) ?? '') : '';
        $dtEnd = (int)($payload['dtend'] ?? 0);
        $dur = $dtEnd > $dtStart ? $dtEnd - $dtStart : 1800;
        $body = [
            'Date' => date('Y-m-d\TH:i:s', $dtStart),
            'ДлительностьСек' => $dur,
            'Пациент_Key' => $patient,
            'Врач_Key' => $doctor,
            'Posted' => true,
        ];
        if ($service !== '') {
            $body['Услуга_Key'] = $service;
        }
        $r = $mapped !== '' && $op !== 'create'
            ? $io->odataPatch('Document_Прием', $mapped, $body)
            : $io->odataCreate('Document_Прием', $body);

        return !empty($r['ok']) ? ['ok' => true, 'ext_id' => (string)$r['id'], 'error' => ''] : $fail((string)$r['error']);
    }
}
