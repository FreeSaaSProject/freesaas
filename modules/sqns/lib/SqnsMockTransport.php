<?php
declare(strict_types=1);

/** Stub JSON replies built from Crm Exchange API 2.1 Swagger and Arnika Postman examples. */
final class SqnsMockTransport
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
        $ok = !isset($json['code']) || (string)$json['code'] === '';
        $http = $ok ? 200 : 404;
        if (isset($json['error']) && $json['error'] === 404) {
            $ok = false;
            $http = 404;
        }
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
        if ($path === 'api/v2/auth' && $method === 'POST') {
            unset($body);
            return [
                'status' => 'success',
                'token' => 'stub-sqns-token',
                'user' => [
                    'id' => 1,
                    'orgId' => 42,
                    'name' => 'Stub Operator',
                    'phone' => '+7(000)000-00-00',
                    'email' => 'api@example.test',
                ],
                'webhookSecret' => 'stub-webhook-secret',
            ];
        }
        if ($path === 'api/v2/hook_settings' && ($method === 'POST' || $method === 'DELETE')) {
            return ['status' => 'success', 'urls' => $body['urls'] ?? []];
        }
        if ($path === 'api/v2/employee' && $method === 'GET') {
            return self::list(self::employees(), $query);
        }
        if (preg_match('#^api/v2/employee/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::employees() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return $row;
                }
            }
            return ['code' => '404', 'message' => 'not found'];
        }
        if ($path === 'api/v2/service' && $method === 'GET') {
            return self::list(self::services(), $query);
        }
        if (preg_match('#^api/v2/service/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::services() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return $row;
                }
            }
            return ['code' => '404', 'message' => 'not found'];
        }
        if ($path === 'api/v2/resource' && $method === 'GET') {
            return [
                ['id' => 1, 'title' => 'Петрова Анна Сергеевна', 'description' => 'Стоматолог', 'rating' => 5],
            ];
        }
        if (preg_match('#^api/v2/resource/(\d+)/date$#', $path, $m) && $method === 'GET') {
            unset($query);
            $from = date('Y-m-d');
            return [
                ['date' => $from],
                ['date' => date('Y-m-d', strtotime('+1 day'))],
            ];
        }
        if (preg_match('#^api/v2/resource/(\d+)/time$#', $path) && $method === 'GET') {
            $date = trim((string)($query['date'] ?? date('Y-m-d')));
            return [
                ['datetime' => $date . ' 09:00:00'],
                ['datetime' => $date . ' 09:30:00'],
                ['datetime' => $date . ' 18:00:00'],
            ];
        }
        if ($path === 'api/v2/client' && $method === 'GET') {
            return self::list(self::clients(), $query);
        }
        if ($path === 'api/v2/client' && $method === 'POST') {
            return ['id' => 1937] + $body;
        }
        if (preg_match('#^api/v2/client/phone/(.+)$#', $path) && $method === 'GET') {
            return self::clients()[0];
        }
        if (preg_match('#^api/v2/client/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::clients() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return $row;
                }
            }
            return ['code' => '404', 'message' => 'not found'];
        }
        if (preg_match('#^api/v2/client/\d+$#', $path) && $method === 'PUT') {
            return ['id' => 2] + $body;
        }
        if (preg_match('#^api/v2/client/\d+$#', $path) && $method === 'DELETE') {
            return ['result' => 'success'];
        }
        if ($path === 'api/v2/visit' && $method === 'GET') {
            return self::list(self::visits(), $query, 100);
        }
        if ($path === 'api/v2/visit' && $method === 'POST') {
            $dt = (string)($body['visit']['appointment']['datetime'] ?? date('Y-m-d H:i:s'));
            return [
                'visitIDs' => [1937],
                'visitItems' => [[
                    'date' => substr($dt, 0, 10),
                    'timestamp' => strtotime($dt) ?: time(),
                    'time' => substr($dt, 11, 5),
                    'paySum' => 0,
                    'name' => 'Консультация специалиста',
                    'employee' => ['id' => 1, 'name' => 'Петрова Анна Сергеевна', 'photo' => ''],
                ]],
                'employee' => ['id' => 1, 'name' => 'Петрова Анна Сергеевна', 'photo' => ''],
                'payments' => false,
            ];
        }
        if (preg_match('#^api/v2/visit/(\d+)$#', $path, $m) && $method === 'GET') {
            foreach (self::visits() as $row) {
                if ((int)$row['id'] === (int)$m[1]) {
                    return $row;
                }
            }
            return ['code' => '404', 'message' => 'not found'];
        }
        if (preg_match('#^api/v2/visit/\d+$#', $path) && $method === 'PUT') {
            return ['visitIDs' => [10], 'payments' => false];
        }
        if (preg_match('#^api/v2/visit/\d+$#', $path) && $method === 'DELETE') {
            return ['result' => 'success'];
        }
        if (preg_match('#^api/v2/visit/\d+/status$#', $path) && $method === 'PUT') {
            return ['result' => 'success', 'status' => (string)($body['status'] ?? '')];
        }
        if ($path === 'api/v2/payments' && $method === 'GET') {
            return self::paymentsList(self::payments(), $query);
        }
        return ['code' => '404', 'message' => 'stub: unknown method ' . $path];
    }

    /** @return list<array<string,mixed>> */
    private static function employees(): array
    {
        return [
            [
                'id' => 1,
                'firstname' => 'Анна',
                'lastname' => 'Петрова',
                'patronymic' => 'Сергеевна',
                'image' => '',
                'position' => 'Стоматолог',
                'rating' => '5',
                'updateAt' => date('Y-m-d H:i:s'),
                'isFired' => false,
                'isDeleted' => false,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function services(): array
    {
        return [
            [
                'id' => 10,
                'title' => 'Консультация специалиста',
                'description' => '',
                'category' => 'Специалисты',
                'durationSeconds' => 1800,
                'price' => ['currencyCode' => 'RUB', 'range' => ['1500.00', '1500.00']],
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function clients(): array
    {
        return [
            [
                'id' => 2,
                'name' => 'Манилов Георгий Георгиевич',
                'firstname' => 'Георгий',
                'lastname' => 'Манилов',
                'patronymic' => 'Георгиевич',
                'phone' => '+7(777)777-77-70',
                'additionalPhone' => '',
                'sex' => 1,
                'birthDate' => '13.02.1990',
                'comment' => '',
                'email' => 'patient@example.test',
                'passportData' => '66 55 444321',
                'address' => 'г Примерск ул. Мира д.2 кв.1',
                'medicalClientData' => [
                    'documentType' => 'passport',
                    'serialDocument' => '66 55',
                    'numberDocument' => '444321',
                    'dateOfIssue' => '01.01.2014',
                    'issuingAuthority' => 'ОВД Примерска',
                ],
            ],
            [
                'id' => 3,
                'name' => 'Безтелефона Пациент',
                'firstname' => 'Пациент',
                'lastname' => 'Безтелефона',
                'patronymic' => '',
                'phone' => '',
                'sex' => 2,
                'birthDate' => '01.01.2000',
                'email' => '',
                'passportData' => '',
                'address' => '',
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function visits(): array
    {
        $today = date('Y-m-d');
        $client = self::clients()[0];
        return [
            [
                'id' => 10,
                'resourceId' => 1,
                'services' => [[
                    'id' => 10,
                    'name' => 'Консультация специалиста',
                    'paySum' => 1500,
                    'price' => '1500.00',
                    'discount' => 0,
                    'amount' => 1,
                ]],
                'totalPrice' => '1500.00',
                'totalCost' => '1500.00',
                'clientId' => 2,
                'clientData' => $client,
                'datetime' => $today . ' 12:00:00',
                'comment' => 'Плановый приём',
                'master_requested' => false,
                'attendance' => 0,
                'deleted' => false,
                'online' => false,
                'author' => 'Петрова Анна Сергеевна',
                'isPaid' => false,
            ],
            [
                'id' => 11,
                'resourceId' => 1,
                'services' => [[
                    'id' => 10,
                    'name' => 'Консультация специалиста',
                    'paySum' => 1500,
                    'price' => '1500.00',
                    'discount' => 0,
                    'amount' => 1,
                ]],
                'totalPrice' => '1500.00',
                'totalCost' => '1500.00',
                'clientId' => 2,
                'clientData' => $client,
                'datetime' => $today . ' 13:00:00',
                'comment' => '',
                'master_requested' => false,
                'attendance' => 1,
                'deleted' => false,
                'online' => false,
                'author' => 'Петрова Анна Сергеевна',
                'isPaid' => true,
            ],
            [
                'id' => 12,
                'resourceId' => 1,
                'services' => [],
                'totalPrice' => '0',
                'totalCost' => '0',
                'clientId' => 2,
                'clientData' => $client,
                'datetime' => $today . ' 14:00:00',
                'comment' => 'Отмена',
                'attendance' => -1,
                'deleted' => true,
                'online' => false,
                'isPaid' => false,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function payments(): array
    {
        return [
            [
                'date' => time(),
                'paymentMethod' => 'cash',
                'paymentTypeId' => 'service-sell',
                'paymentTypeHandle' => 'service-sell',
                'paymentTypeName' => 'Оказание услуг',
                'organizationId' => '42',
                'clientId' => '2',
                'visitId' => '11',
                'amount' => '1500.00',
                'comment' => '',
            ],
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,int>}
     */
    private static function list(array $rows, array $query, int $maxPerPage = 100): array
    {
        $page = max(1, (int)($query['page'] ?? 1));
        $per = (int)($query['perPage'] ?? $maxPerPage);
        $per = max(1, min($maxPerPage, $per > 0 ? $per : $maxPerPage));
        $total = count($rows);
        $last = max(1, (int)ceil($total / $per));
        $slice = array_slice($rows, ($page - 1) * $per, $per);
        return [
            'data' => $slice,
            'meta' => [
                'page' => $page,
                'lastPage' => $last,
                'maxPerPage' => $maxPerPage,
                'total' => $total,
            ],
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $query
     * @return array{data:list<array<string,mixed>>,meta:array<string,mixed>}
     */
    private static function paymentsList(array $rows, array $query): array
    {
        $page = max(1, (int)($query['page'] ?? 1));
        $size = max(1, min(100, (int)($query['pageSize'] ?? 100)));
        $slice = array_slice($rows, ($page - 1) * $size, $size);
        return [
            'data' => $slice,
            'meta' => [
                'page' => $page,
                'pageSize' => $size,
                'maxPerPage' => 100,
                'hasMore' => ($page * $size) < count($rows),
            ],
        ];
    }
}
