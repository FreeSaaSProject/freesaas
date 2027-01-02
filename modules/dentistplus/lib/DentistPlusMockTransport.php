<?php
declare(strict_types=1);

/** Stub JSON replies built from the Dentist Plus partner OpenAPI, with invented names and phones. */
final class DentistPlusMockTransport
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
        $ok = true;
        $http = 200;
        if (is_array($json) && isset($json['error']) && !isset($json['data']) && !isset($json['token']) && !isset($json['id'])) {
            $ok = false;
            $http = ((string)$json['error'] === 'not found') ? 404 : 400;
        }
        $raw = (string)json_encode($json, JSON_UNESCAPED_UNICODE);
        $out = ['ok' => $ok, 'http' => $http, 'json' => $json, 'raw' => $raw];
        if (!$ok) {
            $out['error'] = (string)($json['error'] ?? 'stub error');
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
        if ($path === 'auth' && $method === 'POST') {
            unset($body);
            return [
                'token' => 'stub-dentistplus-token',
                'expires_at' => date('Y-m-d H:i:s', time() + 3600),
            ];
        }
        if ($path === 'branches' && $method === 'GET') {
            return self::paged(self::branches(), $query);
        }
        if ($path === 'doctors' && $method === 'GET') {
            return self::paged(self::doctors(), $query);
        }
        if (preg_match('#^doctors/(\d+)$#', $path, $m) && $method === 'GET') {
            return self::byId(self::doctors(), (int)$m[1]);
        }
        if ($path === 'services' && $method === 'GET') {
            return self::paged(self::services(), $query);
        }
        if ($path === 'chairs' && $method === 'GET') {
            return self::paged([['id' => 7, 'title' => 'Кресло 1', 'is_active' => true]], $query);
        }
        if ($path === 'record_statuses' && $method === 'GET') {
            unset($query);
            return [
                ['id' => 1, 'title' => 'not_confirmed'],
                ['id' => 2, 'title' => 'confirmed'],
                ['id' => 3, 'title' => 'came'],
            ];
        }
        if ($path === 'patients' && $method === 'GET') {
            return self::paged(self::patients(), $query);
        }
        if ($path === 'patients' && $method === 'POST') {
            return ['id' => 1937] + $body;
        }
        if (preg_match('#^patients/(\d+)$#', $path, $m) && $method === 'GET') {
            return self::byId(self::patients(), (int)$m[1]);
        }
        if (preg_match('#^patients/\d+$#', $path) && $method === 'PUT') {
            return ['id' => (int)substr($path, 9)] + $body;
        }
        if ($path === 'visits' && $method === 'GET') {
            return self::paged(self::visits(), $query);
        }
        if ($path === 'visits' && $method === 'POST') {
            return ['id' => 4401] + $body;
        }
        if (preg_match('#^visits/(\d+)$#', $path, $m) && $method === 'GET') {
            return self::byId(self::visits(), (int)$m[1]);
        }
        if (preg_match('#^visits/\d+$#', $path) && $method === 'PUT') {
            return ['id' => (int)substr($path, 7)] + $body;
        }
        if (preg_match('#^visits/\d+/cancel$#', $path) && $method === 'POST') {
            unset($body);
            return true;
        }
        if ($path === 'schedule' && $method === 'GET') {
            $from = trim((string)($query['date_from'] ?? date('Y-m-d')));
            $to = trim((string)($query['date_to'] ?? $from));
            $doctor = (int)($query['doctor_id'] ?? 35);
            $rows = [];
            $cursor = strtotime($from . ' 00:00:00');
            $end = strtotime($to . ' 00:00:00');
            if ($cursor === false) {
                $cursor = strtotime(date('Y-m-d') . ' 00:00:00');
            }
            if ($end === false) {
                $end = $cursor;
            }
            while ($cursor !== false && $cursor <= $end && count($rows) < 100) {
                $rows[] = [
                    'doctor_id' => $doctor > 0 ? $doctor : 35,
                    'chair_id' => 7,
                    'branch_id' => 4,
                    'day' => date('Y-m-d', $cursor),
                    'time_from' => '09:00:00',
                    'time_to' => '18:00:00',
                    'minutes' => 540,
                ];
                $cursor = strtotime('+1 day', $cursor);
            }
            return $rows;
        }
        if ($path === 'payments' && $method === 'GET') {
            return self::paged(self::payments(), $query);
        }
        return ['error' => 'not found'];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $query
     * @return array{meta:array<string,int>,data:list<array<string,mixed>>}
     */
    private static function paged(array $rows, array $query): array
    {
        $page = max(1, (int)($query['page'] ?? 1));
        $per = max(1, min(200, (int)($query['per_page'] ?? 20)));
        $total = count($rows);
        $last = max(1, (int)ceil($total / $per));
        $slice = array_slice($rows, ($page - 1) * $per, $per);
        return [
            'meta' => [
                'current_page' => $page,
                'last_page' => $last,
                'per_page' => $per,
                'total' => $total,
            ],
            'data' => array_values($slice),
        ];
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<string,mixed>
     */
    private static function byId(array $rows, int $id): array
    {
        foreach ($rows as $row) {
            if ((int)($row['id'] ?? 0) === $id) {
                return $row;
            }
        }
        return ['error' => 'not found'];
    }

    /** @return list<array<string,mixed>> */
    private static function branches(): array
    {
        return [
            ['id' => 4, 'title' => 'Stub Clinic', 'address' => 'ул. Примерная, 1', 'email' => 'clinic@example.test', 'phone' => '+7(000)000-00-01'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function doctors(): array
    {
        return [
            [
                'id' => 35,
                'fname' => 'Анна',
                'mname' => 'Сергеевна',
                'lname' => 'Петрова',
                'phone' => '+7(000)000-00-35',
                'email' => 'doctor@example.test',
                'deleted' => false,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function services(): array
    {
        return [
            ['id' => 12, 'title' => 'Осмотр', 'code' => 'EXAM', 'price' => 1500, 'duration' => 30, 'deleted' => false],
            ['id' => 13, 'title' => 'Гигиена', 'code' => 'HYG', 'price' => 4500, 'duration' => 60, 'deleted' => false],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function patients(): array
    {
        return [
            [
                'id' => 79,
                'fname' => 'Иван',
                'mname' => 'Петрович',
                'lname' => 'Сидоров',
                'phone' => '+7(900)000-00-79',
                'email' => 'ivan@example.test',
                'gender' => 'male',
                'date_of_birth' => '1988-03-12',
                'address' => 'ул. Тестовая, 2',
                'passport' => '123456',
                'passport_series' => '4500',
                'passport_given_by' => 'ОВД',
                'passport_issue_date' => '2010-01-15',
                'deleted' => false,
            ],
            [
                'id' => 80,
                'fname' => 'Мария',
                'mname' => '',
                'lname' => 'Безтелефона',
                'phone' => '',
                'email' => '',
                'gender' => 'female',
                'date_of_birth' => '1991-07-01',
                'deleted' => false,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function visits(): array
    {
        $day = date('Y-m-d');
        $doctor = ['id' => 35, 'fname' => 'Анна', 'mname' => 'Сергеевна', 'lname' => 'Петрова'];
        $patient = ['id' => 79, 'fname' => 'Иван', 'mname' => 'Петрович', 'lname' => 'Сидоров'];
        return [
            [
                'id' => 10,
                'start' => $day . ' 10:00:00',
                'end' => $day . ' 10:30:00',
                'doctor' => $doctor,
                'patient' => $patient,
                'status' => 'confirmed',
                'description' => 'Stub visit',
                'branch_id' => 4,
                'price' => 1500,
                'is_cancelled' => false,
                'teeth' => [['id' => 1, 'title' => '11', 'services' => [['id' => 12, 'title' => 'Осмотр', 'final_price' => 1500]]]],
            ],
            [
                'id' => 11,
                'start' => $day . ' 11:00:00',
                'end' => $day . ' 12:00:00',
                'doctor' => $doctor,
                'patient' => $patient,
                'status' => 'came',
                'description' => '',
                'branch_id' => 4,
                'price' => 4500,
                'is_cancelled' => false,
            ],
            [
                'id' => 12,
                'start' => $day . ' 15:00:00',
                'end' => $day . ' 15:30:00',
                'doctor' => $doctor,
                'patient' => $patient,
                'status' => 'confirmed',
                'description' => 'cancelled',
                'branch_id' => 4,
                'price' => 0,
                'is_cancelled' => true,
                'cancel_reason' => 'patient',
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function payments(): array
    {
        return [
            [
                'id' => 543,
                'sum' => 1500,
                'bonus' => 0,
                'date' => date('Y-m-d'),
                'client_id' => 79,
                'visit_id' => 11,
                'payment_type' => 'cash',
            ],
        ];
    }
}
