<?php
declare(strict_types=1);

/** Stub JSON replies built from ArchiMed+ API v5 documentation examples. */
final class ArchimedMockTransport
{
    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        $method = strtoupper($method);
        $path = ltrim($path, '/');
        $qPos = strpos($path, '?');
        $query = [];
        if ($qPos !== false) {
            parse_str(substr($path, $qPos + 1), $query);
            $path = substr($path, 0, $qPos);
        }
        $json = self::route($method, $path, $query, $body ?? []);
        $raw = (string)json_encode($json, JSON_UNESCAPED_UNICODE);
        return ['ok' => true, 'http' => 200, 'json' => $json, 'raw' => $raw];
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $body
     * @return mixed
     */
    private static function route(string $method, string $path, array $query, array $body)
    {
        if ($path === 'buildings' && $method === 'GET') {
            return self::list([
                ['id' => 1, 'name' => 'Корпус 1', 'address' => 'ул. Космонавтов, 41'],
                ['id' => 3, 'name' => 'Корпус 2', 'address' => 'ул. Ямашева, 1'],
            ]);
        }
        if ($path === 'branchs' && $method === 'GET') {
            return self::list([
                ['id' => 1, 'name' => 'Неврологическое отделение'],
                ['id' => 2, 'name' => 'Гинекологическое отделение'],
            ]);
        }
        if ($path === 'rooms' && $method === 'GET') {
            return self::list([
                ['id' => 1, 'name' => 'Кабинет №1', 'build_id' => 1],
                ['id' => 2, 'name' => 'Кабинет №3', 'build_id' => 2],
            ]);
        }
        if ($path === 'doctors' && $method === 'GET') {
            return self::list([
                [
                    'id' => 1,
                    'name' => 'Андреев',
                    'name1' => 'Петр',
                    'name2' => 'Сергеевич',
                    'type' => 'Врач УЗИ',
                    'phone' => '79164143428',
                    'branch_id' => 1,
                    'branch' => 'Неврология 1',
                ],
            ]);
        }
        if ($path === 'services' && $method === 'GET') {
            return self::list([
                [
                    'id' => 10,
                    'kind' => 0,
                    'code' => 'U-000010',
                    'name' => 'Консультация специалиста',
                    'group_id' => 2,
                    'group_name' => 'Специалисты',
                    'duration' => 30,
                    'base_cost' => 1500.50,
                ],
            ]);
        }
        if ($path === 'groupservices' && $method === 'GET') {
            return self::list([
                ['id' => 2, 'code' => '2', 'name' => 'Специалисты', 'owner' => '0', 'order_index' => '00_01'],
            ]);
        }
        if ($path === 'doctor-services' && $method === 'GET') {
            return self::list([
                ['doc_id' => 1, 'service_id' => 10, 'service_cost' => 1500.50],
            ]);
        }
        if ($path === 'talonstatuses' && $method === 'GET') {
            return self::list([
                ['id' => 1, 'name' => 'Запись'],
                ['id' => 2, 'name' => 'Прибыл'],
                ['id' => 3, 'name' => 'Убыл'],
                ['id' => 4, 'name' => 'Отмена'],
            ]);
        }
        if ($path === 'talondeletereasons' && $method === 'GET') {
            return self::list([
                ['id' => 1, 'name' => 'Отмена пациентом'],
                ['id' => 2, 'name' => 'Перенос'],
            ]);
        }
        if ($path === 'medcards' && $method === 'GET') {
            $rows = [];
            foreach (self::medcards() as $row) {
                $rows[] = self::pickFields($row, $query);
            }
            return self::list($rows);
        }
        if (preg_match('#^medcards/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::medcards() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return self::pickFields($row, $query);
                }
            }
            return ['error' => 404, 'message' => 'not found'];
        }
        if ($path === 'medcards' && $method === 'POST') {
            return ['status' => 'Ok', 'id' => 1937];
        }
        if (preg_match('#^medcards/(\d+)/contacts$#', $path) && $method === 'GET') {
            return self::list([
                [
                    'id' => 131,
                    'type_id' => '1',
                    'name' => 'Мобильный телефон',
                    'value' => '+7(012) 345-67-89',
                    'valueclean' => '70123456789',
                    'issend' => '1',
                ],
                [
                    'id' => 132,
                    'type_id' => '3',
                    'name' => 'Электронная почта',
                    'value' => 'patient@example.test',
                    'issend' => 0,
                ],
            ]);
        }
        if ($path === 'contacts' && $method === 'POST') {
            return ['status' => 'Ok', 'id' => 1400];
        }
        if (preg_match('#^contacts/\d+$#', $path) && $method === 'PUT') {
            return ['status' => 'success'];
        }
        if ($path === 'talons' && $method === 'GET') {
            return self::list(self::talons());
        }
        if ($path === 'talons' && $method === 'POST') {
            return ['status' => 'Ok', 'talon_id' => '1937'];
        }
        if (preg_match('#^talons/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::talons() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return $row;
                }
            }
            return ['error' => 404, 'message' => 'not found'];
        }
        if (preg_match('#^talons/\d+$#', $path) && $method === 'PUT') {
            return ['status' => 'success'];
        }
        if (preg_match('#^talons/\d+$#', $path) && $method === 'DELETE') {
            unset($body);
            return ['status' => 'success'];
        }
        if (preg_match('#^talons/\d+/talonservices$#', $path) && $method === 'GET') {
            return self::list([
                ['id' => 1, 'service_id' => 10, 'name' => 'Консультация специалиста', 'cost' => 1500.50],
            ]);
        }
        if ($path === 'intervals' && $method === 'GET') {
            $today = date('d.m.Y');
            return [
                'doctors' => [
                    [
                        'id' => 1,
                        'name' => 'Андреев Петр Сергеевич',
                        'schedules' => [
                            [
                                'id' => '2005',
                                'build_id' => '1',
                                'build_name' => 'Корпус 1',
                                'room' => 'Кабинет №1',
                                'date' => $today,
                                'start' => '09:00',
                                'end' => '18:00',
                                'kind' => '0',
                                'intervals' => [
                                    ['start' => '09:00', 'end' => '09:30', 'free' => true],
                                ],
                            ],
                        ],
                    ],
                ],
            ];
        }
        if ($path === 'accounts' && $method === 'GET') {
            return self::list([
                [
                    'id' => 4,
                    'patient_id' => 7,
                    'creation_datetime' => date('d.m.Y') . ' 14:22:49',
                    'services_cost' => 1500.50,
                    'payments_cost' => 1500.50,
                    'prepayment' => 0,
                    'balance' => 0,
                    'isopen' => 0,
                    'updatedatetime' => date('d.m.Y'),
                ],
            ]);
        }
        if (preg_match('#^accounts/(\d+)/accountcontents$#', $path) && $method === 'GET') {
            return self::list([
                [
                    'id' => 11,
                    'service_id' => 10,
                    'name' => 'Консультация специалиста',
                    'cost' => 1500.50,
                    'doctor_id' => 1,
                ],
            ]);
        }
        if ($path === 'epmz' && $method === 'GET') {
            $mcid = trim((string)($query['mcid'] ?? ''));
            if ($mcid !== '' && $mcid !== '7') {
                return self::list([]);
            }
            return self::list([
                [
                    'id' => 4,
                    'date' => date('d.m.Y') . ' 15:40:16',
                    'html' => '<table><tr><td><b>Диагноз</b></td><td>Z00.0</td></tr></table>',
                    'name' => 'Консультация',
                    'creator' => 'Андреев Петр Сергеевич',
                    'number' => '2',
                    'fullname' => 'Максимов Максим Максимович',
                ],
            ]);
        }
        return ['error' => 404, 'message' => 'stub: unknown method ' . $path];
    }

    /** @return list<array<string,mixed>> */
    private static function medcards(): array
    {
        return [
            [
                'id' => 7,
                'last_name' => 'Максимов',
                'first_name' => 'Максим',
                'middle_name' => 'Максимович',
                'birthdate' => '13.02.1990',
                'gendertype' => '0',
                'creationdate' => '11.10.2016',
                'changedate' => '05.04.2019 14:26:23',
                'number' => '2',
                'work_name' => 'ООО "Агропроммаш"',
                'office_name' => '',
                'profession' => 'Повар',
                'registration_address' => 'г Казань ул. Мира д.2 кв.1',
                'residence_address' => '',
                'contacts' => [
                    [
                        'id' => 131,
                        'type_id' => '1',
                        'name' => 'Мобильный телефон',
                        'value' => '+7(012) 345-67-89',
                        'valueclean' => '70123456789',
                        'issend' => '1',
                    ],
                    [
                        'id' => 132,
                        'type_id' => '3',
                        'name' => 'Электронная почта',
                        'value' => 'patient@example.test',
                        'issend' => 0,
                    ],
                ],
                'documents' => [
                    [
                        'id' => 48,
                        'type_id' => 17,
                        'name' => 'Паспорт гражданина Российской Федерации',
                        'fields' => [
                            [
                                'series' => '11 11',
                                'number' => '222222',
                                'dateissuing' => '01.01.2014',
                                'contentissuing' => 'Отделом УФМС',
                            ],
                        ],
                    ],
                    [
                        'id' => 49,
                        'type_id' => 33,
                        'name' => 'Пенсионное страховое свидетельство (СНИЛС)',
                        'fields' => [
                            ['number' => '111-111-111 11', 'registrationdate' => '18.10.1990'],
                        ],
                    ],
                ],
            ],
            [
                'id' => 8,
                'last_name' => 'Безтелефона',
                'first_name' => 'Пациент',
                'middle_name' => '',
                'birthdate' => '01.01.2000',
                'gendertype' => '2',
                'changedate' => '05.04.2019 14:26:23',
                'contacts' => [],
                'documents' => [],
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function talons(): array
    {
        $today = date('d.m.Y');
        return [
            [
                'id' => 2283,
                'patient_id' => 7,
                'number' => '1576',
                'patient_name' => 'Максимов Максим Максимович',
                'patient_phone' => '+7(012) 345-67-89',
                'info' => 'Плановый приём',
                'begintime' => '12:00:00',
                'endtime' => '12:30:00',
                'date' => $today,
                'datetime' => $today . ' 12:00:00',
                'status_id' => 1,
                'status' => 'Запись',
                'update_datetime' => $today . ' 11:33:33',
                'deleted' => false,
                'room_id' => 1,
                'docs' => [['id' => 1, 'name' => 'Андреев Петр Сергеевич', 'type' => 'Врач УЗИ']],
            ],
            [
                'id' => 2284,
                'patient_id' => 7,
                'number' => '1577',
                'patient_name' => 'Максимов Максим Максимович',
                'patient_phone' => '+7(012) 345-67-89',
                'info' => '',
                'begintime' => '13:00:00',
                'endtime' => '13:30:00',
                'date' => $today,
                'datetime' => $today . ' 13:00:00',
                'status_id' => 3,
                'status' => 'Убыл',
                'update_datetime' => $today . ' 13:40:00',
                'deleted' => false,
                'room_id' => 1,
                'docs' => [['id' => 1, 'name' => 'Андреев Петр Сергеевич', 'type' => 'Врач УЗИ']],
            ],
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array{data:list<array<string,mixed>>,total:int,page:int,limit:int}
     */
    private static function list(array $rows): array
    {
        return ['data' => $rows, 'total' => count($rows), 'page' => 1, 'limit' => 100];
    }

    /**
     * Honour fields[] the way the live gateway does: omitted fields are not returned.
     *
     * @param array<string,mixed> $row
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private static function pickFields(array $row, array $query): array
    {
        $fields = $query['fields'] ?? [];
        if (!is_array($fields) || $fields === []) {
            return $row;
        }
        $out = [];
        foreach ($fields as $field) {
            $key = (string)$field;
            if ($key !== '' && array_key_exists($key, $row)) {
                $out[$key] = $row[$key];
            }
        }
        return $out;
    }
}
