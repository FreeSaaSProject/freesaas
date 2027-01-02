<?php
declare(strict_types=1);

/** Stub JSON replies built from MEDODS API v2 OpenAPI v5.13.0, with invented names and phones. */
final class MedodsMockTransport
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
        $ok = !isset($json['error']);
        $http = $ok ? 200 : 404;
        $raw = (string)json_encode($json, JSON_UNESCAPED_UNICODE);
        $out = ['ok' => $ok, 'http' => $http, 'json' => $json, 'raw' => $raw];
        if (!$ok) {
            $out['error'] = (string)($json['message'] ?? $json['error'] ?? 'stub error');
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $body
     * @return mixed
     */
    private static function route(string $method, string $path, array $query, array $body)
    {
        if ($path === 'users' && $method === 'GET') {
            return self::list(self::users(), $query);
        }
        if ($path === 'clinics' && $method === 'GET') {
            return self::list(self::clinics(), $query);
        }
        if ($path === 'entry_types' && $method === 'GET') {
            return self::list(self::entryTypes(), $query);
        }
        if ($path === 'appointments/types' && $method === 'GET') {
            return self::list(self::appointmentTypes(), $query);
        }
        if ($path === 'appointments/sources' && $method === 'GET') {
            return self::list(self::appointmentSources(), $query);
        }
        if ($path === 'clients' && $method === 'GET') {
            return self::list(self::clients(), $query);
        }
        if ($path === 'clients' && $method === 'POST') {
            return ['id' => 9001] + $body;
        }
        if (preg_match('#^clients/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::clients() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return $row;
                }
            }
            return ['error' => 404, 'message' => 'not found'];
        }
        if (preg_match('#^clients/\d+$#', $path) && $method === 'PATCH') {
            return ['id' => 2] + $body;
        }
        if ($path === 'appointments' && $method === 'GET') {
            return self::list(self::appointments(), $query);
        }
        if ($path === 'appointments' && $method === 'POST') {
            return ['id' => 9002] + $body;
        }
        if (preg_match('#^appointments/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::appointments() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return $row;
                }
            }
            return ['error' => 404, 'message' => 'not found'];
        }
        if (preg_match('#^appointments/\d+$#', $path) && $method === 'PATCH') {
            return ['id' => 10] + $body;
        }
        if ($path === 'payments' && $method === 'GET') {
            return self::list(self::payments(), $query);
        }
        if ($path === 'schedule' && $method === 'POST') {
            $start = (string)($body['startDate'] ?? date('Y-m-d'));
            $end = (string)($body['endDate'] ?? $start);
            $userIds = is_array($body['userIds'] ?? null) ? $body['userIds'] : [35];
            $grid = [];
            for ($ts = strtotime($start . ' 00:00:00'); $ts !== false && $ts <= strtotime($end . ' 00:00:00'); $ts += 86400) {
                $day = date('Y-m-d', $ts);
                $grid[$day] = [];
                foreach ($userIds as $uid) {
                    $grid[$day][(string)(int)$uid] = [
                        'appointments' => [],
                        'worktimes' => [
                            [
                                'availabilityForOnlineRecording' => 'arbitrary',
                                'timeRange' => '09:00-18:00',
                                'cabinet' => 'Кабинет 1',
                            ],
                        ],
                    ];
                }
            }
            return ['vacations' => new stdClass(), 'grid' => $grid];
        }
        if ($path === 'protocols' && $method === 'GET') {
            return self::list(self::protocols(), $query);
        }
        if (preg_match('#^protocols/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::protocols() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return $row;
                }
            }
            return ['error' => 404, 'message' => 'not found'];
        }
        return ['error' => 404, 'message' => 'stub: unknown method ' . $path];
    }

    /** @return list<array<string,mixed>> */
    private static function users(): array
    {
        return [
            [
                'id' => 35,
                'surname' => 'Петрова',
                'name' => 'Анна',
                'secondName' => 'Сергеевна',
                'email' => 'doctor@example.test',
                'phone' => '79000000001',
                'status' => 'active',
                'hasAppointment' => true,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function clinics(): array
    {
        return [
            [
                'id' => 4,
                'title' => 'Клиника Пример',
                'phone1' => '74950000000',
                'email' => 'clinic@example.test',
                'timeZone' => 'Europe/Moscow',
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function entryTypes(): array
    {
        return [
            [
                'id' => 143,
                'title' => 'Консультация специалиста',
                'price' => '1500.0',
                'archived' => false,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function appointmentTypes(): array
    {
        return [
            ['id' => 3, 'title' => 'Первичный приём'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function appointmentSources(): array
    {
        return [
            ['id' => 1, 'title' => 'Администратор'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function clients(): array
    {
        return [
            [
                'id' => 79,
                'surname' => 'Манилов',
                'name' => 'Георгий',
                'secondName' => 'Георгиевич',
                'phone' => '79007777770',
                'email' => 'patient@example.test',
                'birthdate' => '1990-02-13',
                'sex' => 'male',
                'address' => [
                    'city' => 'Примерск',
                    'street' => 'Мира',
                    'house' => '2',
                    'flat' => '1',
                ],
                'idCard' => [
                    'type' => 'passport',
                    'series' => '66 55',
                    'number' => '444321',
                    'issuedBy' => 'ОВД Примерска',
                    'issueDate' => '2014-01-01',
                ],
                'snils' => '000-000-000 00',
                'inn' => '000000000000',
            ],
            [
                'id' => 80,
                'surname' => 'Безтелефона',
                'name' => 'Пациент',
                'secondName' => '',
                'phone' => '',
                'sex' => 'female',
                'birthdate' => '2000-01-01',
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function appointments(): array
    {
        $today = date('Y-m-d');
        return [
            [
                'id' => 10,
                'userId' => 35,
                'clientId' => 79,
                'clinicId' => 4,
                'status' => 'approved',
                'date' => $today,
                'time' => '12:00',
                'duration' => 40,
                'entryTypeIds' => [143],
                'note' => 'Плановый приём',
                'clientComment' => '',
            ],
            [
                'id' => 11,
                'userId' => 35,
                'clientId' => 79,
                'clinicId' => 4,
                'status' => 'arrived',
                'date' => $today,
                'time' => '13:00',
                'duration' => 40,
                'entryTypeIds' => [143],
                'note' => '',
            ],
            [
                'id' => 12,
                'userId' => 35,
                'clientId' => 79,
                'clinicId' => 4,
                'status' => 'canceled_by_clinic',
                'date' => $today,
                'time' => '14:00',
                'duration' => 40,
                'entryTypeIds' => [],
                'note' => 'Отмена',
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function payments(): array
    {
        return [
            [
                'id' => 543,
                'clinicId' => 4,
                'destinationClientId' => 79,
                'orderId' => 93,
                'date' => date('Y-m-d'),
                'byCash' => 1500.0,
                'totalPaid' => 1500.0,
                'totalIncome' => 1500.0,
                'kind' => 'order_full',
                'baseKind' => 'income',
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function protocols(): array
    {
        return [
            [
                'id' => 760406,
                'title' => 'Первичный прием терапевта',
                'date' => date('Y-m-d'),
                'time' => '14:30',
                'clientId' => 79,
                'clinicId' => 4,
                'doctorId' => 35,
                'html' => '<p>Жалобы: головная боль</p>',
                'complaints' => ['Головная боль'],
                'diagnoses' => [
                    ['id' => 1, 'code' => 'J06.9', 'title' => 'ОРВИ'],
                ],
            ],
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,totalItems:int}
     */
    private static function list(array $rows, array $query): array
    {
        $offset = max(0, (int)($query['offset'] ?? 0));
        $limit = max(1, min(100, (int)($query['limit'] ?? 100)));
        $slice = array_slice($rows, $offset, $limit);
        return [
            'data' => $slice,
            'totalItems' => count($rows),
        ];
    }
}
