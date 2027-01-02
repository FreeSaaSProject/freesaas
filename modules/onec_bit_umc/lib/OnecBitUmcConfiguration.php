<?php
declare(strict_types=1);

require_once __DIR__ . '/OnecBitUmcExtensions.php';

/**
 * 1C configuration plugin "BIT.UMC" (medical information system on 1C).
 *
 * DRAFT. Object and field names were checked against `$metadata` of BIT.UMC KORP 2.1.25 (platform 8.3.25) and a
 * sample of one day; totals have not been reconciled with the clinic's own reports yet.
 *
 * - Staff: `Catalog_Сотрудники`; services: `Catalog_Номенклатура` (Услуга / Набор). Prices come from
 *   `InformationRegister_ЦеныНоменклатуры` of the main price list (OnecBitUmcExtensions).
 * - Visits, payments and refunds all come from `Document_ОказаниеУслуг`: `ВидОперации` tells a sale from a refund,
 *   the `Работы` lines carry the services, the `Оплата` lines the money received.
 *   A visit's sum is `СуммаДокумента`, including a zero header; the line total is used only when the header is absent.
 *   An unposted or deletion-marked sale or refund that was already imported is returned as a cancel row.
 * - Patients: the `Клиент_Key` reference of a sale (or of an appointment / certificate / call). In the identified
 *   mode the card comes from `Catalog_Клиенты` and the phone and e-mail from `InformationRegister_КонтактнаяИнформация`;
 *   a patient without a phone is skipped. `Catalog_Клиенты` is not published on the checked base.
 *   Opt-in `patient_name_fallback` recovers names from other documents; opt-in `patient_documents` adds passport and addresses.
 * - Optional entities (branches, rooms, schedules, appointments, certificates, payroll, …) live in
 *   OnecBitUmcExtensions and are skipped when 1C does not expose them or their module is off.
 *
 * Privacy: identifying fields are `pseudo: drop`; `default:false` fields are listed only to document that they are
 * deliberately never requested.
 */
final class OnecBitUmcConfiguration implements OnecConfiguration, OnecWritable
{
    private const SALE = 'ПродажаКлиенту';
    private const REFUND = 'ВозвратКлиенту';
    private const MONEY = ['Наличными', 'Безналичные'];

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
        $need = ['Document_ОказаниеУслуг', 'Catalog_Сотрудники', 'Catalog_Номенклатура'];
        foreach ($need as $set) {
            if (!in_array($set, $entitySets, true)) {
                return false;
            }
        }

        return true;
    }

    public function entities(): array
    {
        $int = static fn (string $src): array => ['src' => $src, 'class' => 'internal', 'pseudo' => 'keep'];
        $fin = static fn (string $src): array => ['src' => $src, 'class' => 'financial', 'pseudo' => 'keep'];
        $never = static fn (string $src, string $class = 'personal'): array => ['src' => $src, 'class' => $class, 'pseudo' => 'drop', 'default' => false];
        $deletion = $int('DeletionMark');
        $doc = [
            'date' => $int('Date'),
            'operation' => $int('ВидОперации'),
            'posted' => $int('Posted'),
            'deletion_mark' => $deletion,
        ];
        $money = $doc + [
            'amount' => $fin('СуммаДокумента'),
            'payment_kind' => $int('Оплата/ВидОплаты'),
            'payment_amount' => $fin('Оплата/Сумма'),
        ];
        $sales = ['set' => 'Document_ОказаниеУслуг', 'key' => 'Ref_Key', 'cursor' => ['type' => 'datetime', 'field' => 'Date', 'refresh_days' => 62]];

        $opt = static fn (string $src): array => $int($src) + ['optional' => true];
        $money['branch_ref'] = $opt('Филиал_Key');
        $departments = OnecBitUmcExtensions::departments();

        return [
            'doctor' => [
                'sink' => 'staff', 'set' => 'Catalog_Сотрудники', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'full', 'refresh_hours' => 24],
                'fields' => [
                    'name' => ['src' => 'Description', 'class' => 'personal', 'pseudo' => 'drop', 'optin' => 'keep_staff_names'],
                    'is_folder' => $int('IsFolder'),
                    'archived' => $int('Архив'),
                    'deletion_mark' => $deletion,
                    'department' => $opt('Подразделение_Key'),
                    'position_ref' => $opt('Должность_Key'),
                    'snils' => $never('СНИЛС'),
                    'inn' => $never('бит_ИНН'),
                    'birthday' => $never('ДатаРождения'),
                ],
                'lookups' => ['departments' => $departments, 'positions' => OnecBitUmcExtensions::positions()],
            ],
            'service' => [
                'sink' => 'service', 'set' => 'Catalog_Номенклатура', 'key' => 'Ref_Key',
                'cursor' => ['type' => 'full', 'refresh_hours' => 24],
                'fields' => [
                    'name' => ['src' => 'Description', 'class' => 'public', 'pseudo' => 'keep'],
                    'kind' => $int('ВидНоменклатуры'),
                    'hours' => $int('ПродолжительностьЧас'),
                    'minutes' => $int('ПродолжительностьМин'),
                    'direction' => $opt('КатегорияВыработки_Key'),
                    'is_folder' => $int('IsFolder'),
                    'archived' => $int('Архив'),
                    'deletion_mark' => $deletion,
                ],
            ],
            'patient' => $sales + [
                'sink' => 'client', 'create_only' => true, 'id_field' => 'patient_ref',
                'lookups' => OnecBitUmcExtensions::patientLookups(),
                'fields' => [
                    'patient_ref' => $int('Клиент_Key'),
                    'posted' => $int('Posted'),
                    'deletion_mark' => $deletion,
                    'phone' => $never('ТелефонЧек'),
                    'email' => $never('АдресEmailЧек'),
                ],
            ],
            'visit' => $sales + [
                'sink' => 'procedure',
                'fields' => $doc + [
                    'date_start' => $int('ДатаНачала'),
                    'date_end' => $int('ДатаОкончания'),
                    'amount' => $fin('СуммаДокумента'),
                    'patient_ref' => $int('Клиент_Key'),
                    'doctor_ref' => $int('Сотрудник_Key'),
                    'line_service' => $int('Работы/Номенклатура_Key'),
                    'line_amount' => $fin('Работы/Сумма'),
                    'line_doctor' => $int('Работы/Сотрудник_Key'),
                    'branch_ref' => $opt('Филиал_Key'),
                    'comment' => $never('Комментарий'),
                ],
            ],
            'payment' => $sales + ['sink' => 'cash_move', 'ledger' => 'in', 'fields' => $money],
            'refund' => $sales + ['sink' => 'refund', 'ledger' => 'refund', 'fields' => $money],
        ] + OnecBitUmcExtensions::entities();
    }

    public function map(string $entity, array $f): ?array
    {
        $ext = trim((string)($f['external_id'] ?? ''));
        if ($ext === '') {
            return null;
        }
        $enabled = OnecValue::bool($f['deletion_mark'] ?? false) ? 0 : 1;
        $active = $enabled === 1 && !OnecValue::bool($f['archived'] ?? false) ? 1 : 0;
        $posted = OnecValue::bool($f['posted'] ?? false) && $enabled === 1;
        $operation = (string)($f['operation'] ?? '');

        switch ($entity) {
            case 'patient':
                $ref = trim((string)($f['patient_ref'] ?? ''));
                if ($ref === '' || (!$posted && empty($f['_ensure']))) {
                    return null;
                }

                return OnecBitUmcExtensions::patient($ref, $f);

            case 'doctor':
                if (OnecValue::bool($f['is_folder'] ?? false)) {
                    return null;
                }
                $row = ['external_id' => $ext, 'enabled' => $active];
                $branch = OnecBitUmcExtensions::departmentBranch($f, (string)($f['department'] ?? ''));
                if ($branch !== '') {
                    $row['branch_external_id'] = $branch;
                }
                $position = OnecBitUmcExtensions::positionTitle($f, (string)($f['position_ref'] ?? ''));
                if ($position !== '') {
                    $row['position'] = $position;
                }
                if (isset($f['name']) && $f['name'] !== '') {
                    $row['name'] = (string)$f['name'];
                }

                return $row;

            case 'service':
                $name = trim((string)($f['name'] ?? ''));
                if ($name === '' || OnecValue::bool($f['is_folder'] ?? false) || !in_array((string)($f['kind'] ?? ''), ['Услуга', 'Набор'], true)) {
                    return null;
                }

                return [
                    'external_id' => $ext, 'name' => $name,
                    'time_sec' => max(0, (int)($f['hours'] ?? 0)) * 3600 + max(0, (int)($f['minutes'] ?? 0)) * 60,
                    'enabled' => $active,
                    'type_external_id' => (string)($f['direction'] ?? ''),
                    'category_external_id' => (string)($f['direction'] ?? ''),
                ];

            case 'visit':
                if ($operation !== self::SALE) {
                    return null;
                }
                $start = OnecValue::ts($f['date_start'] ?? null) ?: OnecValue::ts($f['date'] ?? null);
                if (!$posted || $enabled === 0) {
                    return ['external_id' => $ext, 'cancelled' => 1, 'dtstart' => $start > 0 ? $start : 1];
                }
                if ($start < 1) {
                    return null;
                }
                $end = OnecValue::ts($f['date_end'] ?? null);
                $services = self::lines($f['line_service'] ?? []);
                $amounts = self::lines($f['line_amount'] ?? []);
                $doctors = self::lines($f['line_doctor'] ?? []);
                $total = 0.0;
                $main = null;
                foreach ($services as $i => $service) {
                    $sum = OnecValue::amount($amounts[$i] ?? 0);
                    $total += $sum;
                    if ((string)$service !== '' && ($main === null || $sum > OnecValue::amount($amounts[$main] ?? 0))) {
                        $main = $i;
                    }
                }
                $doctor = (string)($f['doctor_ref'] ?? '');
                if ($doctor === '' && $main !== null) {
                    $doctor = (string)($doctors[$main] ?? '');
                }
                $headerPresent = array_key_exists('amount', $f) && $f['amount'] !== '' && $f['amount'] !== null;
                $header = OnecValue::amount($f['amount'] ?? 0);

                return [
                    'external_id' => $ext, 'dtstart' => $start, 'dtend' => $end > $start ? $end : $start + 1800,
                    'summ' => $headerPresent ? round($header, 2) : round($total, 2),
                    'client_external_id' => (string)($f['patient_ref'] ?? ''),
                    'staff_external_id' => $doctor,
                    'service_external_id' => $main !== null ? (string)$services[$main] : '',
                    'branch_external_id' => (string)($f['branch_ref'] ?? ''),
                ];

            case 'payment':
            case 'refund':
                if ($operation !== ($entity === 'payment' ? self::SALE : self::REFUND)) {
                    return null;
                }
                $at = OnecValue::ts($f['date'] ?? null);
                if (!$posted || $enabled === 0) {
                    return ['external_id' => $ext, 'cancelled' => 1, 'summ' => 0, 'dt' => $at > 0 ? $at : 1];
                }
                $tender = self::tender($f);
                $sum = $tender['pay_cash'] + $tender['pay_card'];
                if ($entity === 'refund' && $sum <= 0 && $tender['lines'] === 0) {
                    $sum = OnecValue::amount($f['amount'] ?? 0);
                }
                $kinds = [
                    'pay_cash' => round($tender['pay_cash'], 2),
                    'pay_card' => round($tender['pay_card'], 2),
                    'pay_certificate' => round($tender['pay_certificate'], 2),
                    'pay_company' => round($tender['pay_company'], 2),
                    'pay_other' => round($tender['pay_other'], 2),
                ];
                if ($at < 1) {
                    return null;
                }
                if ($sum <= 0) {
                    return $tender['lines'] > 0 ? ['external_id' => $ext, 'cancelled' => 1, 'summ' => 0, 'dt' => $at] + $kinds : null;
                }
                $row = ['external_id' => $ext, 'summ' => round($sum, 2), 'dt' => $at] + $kinds;
                if ((string)($f['branch_ref'] ?? '') !== '') {
                    $row['branch_external_id'] = (string)$f['branch_ref'];
                }

                return $row;
        }

        return OnecBitUmcExtensions::map($entity, $ext, $f);
    }

    /**
     * Split 1C payment lines. Cash and card stay in the ledger; the other kinds are counted only.
     *
     * @param array<string,mixed> $f
     * @return array{pay_cash:float,pay_card:float,pay_certificate:float,pay_company:float,pay_other:float,lines:int}
     */
    private static function tender(array $f): array
    {
        $out = ['pay_cash' => 0.0, 'pay_card' => 0.0, 'pay_certificate' => 0.0, 'pay_company' => 0.0, 'pay_other' => 0.0, 'lines' => 0];
        $kinds = self::lines($f['payment_kind'] ?? []);
        foreach (self::lines($f['payment_amount'] ?? []) as $i => $amount) {
            $out['lines']++;
            $kind = (string)($kinds[$i] ?? '');
            $sum = OnecValue::amount($amount);
            if ($kind === 'Наличными') {
                $out['pay_cash'] += $sum;
            } elseif ($kind === 'Безналичные') {
                $out['pay_card'] += $sum;
            } elseif ($kind === 'ЗаСчетФирмы') {
                $out['pay_company'] += $sum;
            } elseif (str_contains(mb_strtolower($kind), 'сертификат')) {
                $out['pay_certificate'] += $sum;
            } else {
                $out['pay_other'] += $sum;
            }
        }

        return $out;
    }

    /**
     * @param mixed $v
     * @return list<mixed>
     */
    public static function lines($v): array
    {
        return is_array($v) ? array_values(array_map(static fn ($x) => is_scalar($x) ? $x : '', $v)) : [];
    }

    public function fixtures(): array
    {
        $guid = static fn (int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n);
        $doctors = [
            ['Ref_Key' => $guid(101), 'IsFolder' => false, 'DeletionMark' => false, 'Архив' => false, 'Description' => 'Врачёв Иван Сергеевич', 'СНИЛС' => '000-000-000 00'],
            ['Ref_Key' => $guid(102), 'IsFolder' => false, 'DeletionMark' => false, 'Архив' => false, 'Description' => 'Лечебная Мария Павловна', 'СНИЛС' => '000-000-000 00'],
            ['Ref_Key' => $guid(103), 'IsFolder' => true, 'DeletionMark' => false, 'Description' => 'Отделение'],
        ];
        $services = [];
        foreach ([201 => 'Консультация', 202 => 'Процедура', 203 => 'Диагностика'] as $n => $name) {
            $services[] = ['Ref_Key' => $guid($n), 'IsFolder' => false, 'DeletionMark' => false, 'Архив' => false, 'Description' => $name,
                'ВидНоменклатуры' => 'Услуга', 'ПродолжительностьЧас' => 0, 'ПродолжительностьМин' => 30];
        }
        $services[] = ['Ref_Key' => $guid(204), 'IsFolder' => false, 'DeletionMark' => false, 'Архив' => false, 'Description' => 'Перчатки',
            'ВидНоменклатуры' => 'Материал', 'ПродолжительностьЧас' => 0, 'ПродолжительностьМин' => 0];

        $docs = [];
        for ($i = 1; $i <= 6; $i++) {
            $day = sprintf('2026-05-%02dT10:%02d:00', $i, $i * 5);
            $sum = 2500 + 1500 * ($i % 3);
            $doctor = $guid(101 + $i % 2);
            $docs[] = [
                'Ref_Key' => $guid(300 + $i), 'DeletionMark' => false, 'Posted' => $i !== 6, 'Date' => $day,
                'ДатаНачала' => $day, 'ДатаОкончания' => date('Y-m-d\TH:i:s', (int)strtotime($day) + 1800),
                'ВидОперации' => self::SALE, 'СуммаДокумента' => $sum, 'Клиент_Key' => $guid(1 + $i % 3), 'Сотрудник_Key' => $doctor,
                'ТелефонЧек' => '+7 (999) 000-00-01', 'Комментарий' => 'вымышленный комментарий',
                'Контрагент_Key' => $i === 1 ? $guid(804) : '00000000-0000-0000-0000-000000000000',
                'Работы' => [['Номенклатура_Key' => $guid(201 + $i % 3), 'Сумма' => $i === 1 ? $sum + 400 : $sum, 'Сотрудник_Key' => $doctor, 'НеОплачиваетсяПолисом' => $i === 1, 'СуммаНеПоПолису' => $i === 1 ? 100 : 0]],
                'Оплата' => [['ВидОплаты' => $i % 2 ? 'Безналичные' : 'Наличными', 'Сумма' => $sum]],
            ];
        }
        $docs[] = [
            'Ref_Key' => $guid(501), 'DeletionMark' => false, 'Posted' => true, 'Date' => '2026-05-05T12:00:00',
            'ДатаНачала' => '2026-05-05T12:00:00', 'ДатаОкончания' => '2026-05-05T12:00:00',
            'ВидОперации' => self::REFUND, 'СуммаДокумента' => 1000, 'Клиент_Key' => $guid(1), 'Сотрудник_Key' => $guid(101),
            'Работы' => [['Номенклатура_Key' => $guid(201), 'Сумма' => 1000, 'Сотрудник_Key' => $guid(101)]],
            'Оплата' => [['ВидОплаты' => 'Безналичные', 'Сумма' => 1000]],
        ];
        $docs[] = [
            'Ref_Key' => $guid(502), 'DeletionMark' => false, 'Posted' => true, 'Date' => '2026-05-05T13:00:00',
            'ДатаНачала' => '2026-05-05T13:00:00', 'ДатаОкончания' => '2026-05-05T13:00:00',
            'ВидОперации' => self::REFUND, 'СуммаДокумента' => 2580, 'Клиент_Key' => $guid(2), 'Сотрудник_Key' => $guid(102),
            'Работы' => [['Номенклатура_Key' => $guid(202), 'Сумма' => 2580, 'Сотрудник_Key' => $guid(102)]],
            'Оплата' => [],
        ];

        return OnecBitUmcExtensions::fixtures(['Catalog_Сотрудники' => $doctors, 'Catalog_Номенклатура' => $services, 'Document_ОказаниеУслуг' => $docs]);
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
            $body = ['Description' => $name !== '' ? $name : (string)($fields['name'] ?? '')];
            $mapped = ImportIdMapRepository::findExtId('onec', $tenant, 'client', $localId) ?? '';
            $r = $mapped !== '' ? $io->odataPatch('Catalog_Клиенты', $mapped, $body) : $io->odataCreate('Catalog_Клиенты', $body);

            return !empty($r['ok']) ? ['ok' => true, 'ext_id' => (string)$r['id'], 'error' => ''] : $fail((string)$r['error'] !== '' ? (string)$r['error'] : 'client_write_failed');
        }
        if ($entity !== 'appointment' && $entity !== 'booking') {
            return $fail('unsupported_entity');
        }
        $mapped = ImportIdMapRepository::findExtId('onec', $tenant, 'appointment', $localId) ?? '';
        if ($op === 'delete') {
            if ($mapped === '') {
                return ['ok' => true, 'ext_id' => '', 'error' => ''];
            }
            $r = $io->odataDelete('Document_Заявка', $mapped);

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
        $dtEnd = (int)($payload['dtend'] ?? 0);
        if ($dtEnd <= $dtStart) {
            $dtEnd = $dtStart + 1800;
        }
        $body = [
            'Date' => date('Y-m-d\TH:i:s', $dtStart),
            'ДатаНачала' => date('Y-m-d\TH:i:s', $dtStart),
            'ДатаОкончания' => date('Y-m-d\TH:i:s', $dtEnd),
            'Клиент_Key' => $patient,
            'Сотрудник_Key' => $doctor,
        ];
        $goodLocal = (int)($payload['id_good'] ?? 0);
        $service = $goodLocal > 0 ? (ImportIdMapRepository::findExtId('onec', $tenant, 'service', $goodLocal) ?? '') : '';
        if ($service !== '') {
            $body['Работы'] = [['Номенклатура_Key' => $service]];
        }
        $r = $mapped !== '' && $op !== 'create'
            ? $io->odataPatch('Document_Заявка', $mapped, $body)
            : $io->odataCreate('Document_Заявка', $body);

        return !empty($r['ok']) ? ['ok' => true, 'ext_id' => (string)$r['id'], 'error' => ''] : $fail((string)$r['error']);
    }
}
