<?php
declare(strict_types=1);

/**
 * Stub JSON replies for the DentalPRO draft contract.
 * Object names follow published webhook entities; names and phones are invented.
 */
final class DentalproMockTransport
{
    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        unset($method);
        $path = ltrim($path, '/');
        $json = self::route($path, $body ?? []);
        $ok = true;
        $http = 200;
        if (is_array($json) && (int)($json['error'] ?? 0) === 1) {
            $ok = false;
            $code = (int)(($json['data']['code'] ?? 400));
            $http = $code >= 400 ? $code : 400;
        }
        $raw = (string)json_encode($json, JSON_UNESCAPED_UNICODE);
        $out = ['ok' => $ok, 'http' => $http, 'json' => $json, 'raw' => $raw];
        if (!$ok) {
            $data = is_array($json['data'] ?? null) ? $json['data'] : [];
            $out['error'] = (string)($data['desc'] ?? 'stub error');
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $body
     * @return array<string,mixed>
     */
    private static function route(string $method, array $body): array
    {
        $ok = static function ($data): array {
            return ['error' => 0, 'data' => $data];
        };
        if ($method === 'getDoctors') {
            return $ok(self::doctors());
        }
        if ($method === 'getBranches') {
            return $ok(self::branches());
        }
        if ($method === 'getServices') {
            return $ok(self::services());
        }
        if ($method === 'getPatients') {
            return $ok(self::patients());
        }
        if ($method === 'getPatient') {
            $id = (int)($body['patient_id'] ?? $body['id'] ?? 0);
            foreach (self::patients() as $row) {
                if ((int)($row['patient_id'] ?? 0) === $id) {
                    return $ok($row);
                }
            }
            return ['error' => 1, 'data' => ['code' => 404, 'desc' => 'patient not found']];
        }
        if ($method === 'createPatient') {
            return $ok(['patient_id' => 1937] + $body);
        }
        if ($method === 'updatePatient') {
            return $ok(['patient_id' => (int)($body['patient_id'] ?? 0)] + $body);
        }
        if ($method === 'getRecords' || $method === 'mediline_records') {
            return $ok(self::records());
        }
        if ($method === 'getRecord') {
            $id = (int)($body['id'] ?? $body['record_id'] ?? $body['appointment_id'] ?? 0);
            foreach (self::records() as $row) {
                if ((int)($row['id'] ?? 0) === $id) {
                    return $ok($row);
                }
            }
            return ['error' => 1, 'data' => ['code' => 404, 'desc' => 'record not found']];
        }
        if ($method === 'getFacts' || $method === 'medical_appointments_records_fact') {
            return $ok(self::facts());
        }
        if ($method === 'getRecordServices') {
            return $ok([
                ['record_id' => 11, 'appointment_id' => 11, 'service_id' => 13, 'title' => 'Гигиена', 'count' => 1, 'price' => 4500],
            ]);
        }
        if ($method === 'createRecord') {
            return $ok(['id' => 4401, 'record_id' => 4401]);
        }
        if ($method === 'cancelRecord' || $method === 'confirmRecord') {
            return $ok(['result' => true]);
        }
        if ($method === 'getSchedule') {
            $from = DentalproFields::toYmd((string)($body['date_from'] ?? date('Y-m-d')));
            $to = DentalproFields::toYmd((string)($body['date_to'] ?? $from));
            $doctor = (int)($body['user_id'] ?? $body['doctor_id'] ?? 9);
            $rows = [];
            $cursor = strtotime(($from !== '' ? $from : date('Y-m-d')) . ' 00:00:00');
            $end = strtotime(($to !== '' ? $to : date('Y-m-d')) . ' 00:00:00');
            if ($cursor === false) {
                $cursor = strtotime(date('Y-m-d') . ' 00:00:00');
            }
            if ($end === false) {
                $end = $cursor;
            }
            while ($cursor !== false && $cursor <= $end && count($rows) < 31) {
                $day = date('Y-m-d', $cursor);
                $rows[] = [
                    'user_id' => $doctor > 0 ? $doctor : 9,
                    'doctor_id' => $doctor > 0 ? $doctor : 9,
                    'branch_id' => 4,
                    'date' => $day,
                    'time_start' => $day . ' 09:00:00',
                    'time_end' => $day . ' 18:00:00',
                ];
                $cursor = strtotime('+1 day', $cursor);
            }
            return $ok($rows);
        }
        if ($method === 'getPayments' || $method === 'cashbox_paid') {
            return $ok(self::payments());
        }
        if ($method === 'createPayment') {
            return $ok(['id' => 8801] + $body);
        }
        return ['error' => 1, 'data' => ['code' => 404, 'desc' => 'unknown method']];
    }

    /** @return list<array<string,mixed>> */
    private static function branches(): array
    {
        return [
            ['id' => 4, 'title' => 'Stub Clinic', 'name' => 'Stub Clinic', 'address' => 'ул. Примерная, 1', 'phone' => '+7(000)000-00-01'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function doctors(): array
    {
        return [
            [
                'id' => 9,
                'name' => 'Петрова Анна Сергеевна',
                'profession' => 'Стоматолог',
                'phone' => '+7(000)000-00-35',
                'email' => 'doctor@example.test',
                'is_deleted' => false,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function services(): array
    {
        return [
            ['id' => 12, 'title' => 'Осмотр', 'code' => 'EXAM', 'price' => 1500, 'duration' => 30],
            ['id' => 13, 'title' => 'Гигиена', 'code' => 'HYG', 'price' => 4500, 'duration' => 60],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function patients(): array
    {
        return [
            [
                'patient_id' => 79,
                'id' => 79,
                'last_name' => 'Сидоров',
                'first_name' => 'Иван',
                'third_name' => 'Петрович',
                'mobile' => '+7(900)000-00-79',
                'phone' => '+7(900)000-00-79',
                'email' => 'ivan@example.test',
                'gender' => 1,
                'birth_date' => '12.03.1988',
                'address' => ['fullAddress' => 'ул. Тестовая, 2'],
                'documents' => [['series' => '4500', 'number' => '123456', 'issued_by' => 'ОВД', 'date' => '15.01.2010']],
                'is_deleted' => false,
            ],
            [
                'patient_id' => 80,
                'id' => 80,
                'last_name' => 'Безтелефона',
                'first_name' => 'Мария',
                'third_name' => '',
                'mobile' => '',
                'phone' => '',
                'email' => '',
                'gender' => 2,
                'birth_date' => '01.07.1991',
                'is_deleted' => false,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function records(): array
    {
        $day = date('Y-m-d');
        return [
            [
                'id' => 10,
                'record_id' => 10,
                'appointment_id' => 10,
                'time_start' => $day . ' 10:00:00',
                'time_end' => $day . ' 10:30:00',
                'doctor_id' => 9,
                'user_id' => 9,
                'patient_id' => 79,
                'branch_id' => 4,
                'status' => 'confirmed',
                'last_comment' => 'Stub visit',
                'sum_value' => 0,
            ],
            [
                'id' => 11,
                'record_id' => 11,
                'appointment_id' => 11,
                'time_start' => $day . ' 11:00:00',
                'time_end' => $day . ' 12:00:00',
                'doctor_id' => 9,
                'user_id' => 9,
                'patient_id' => 79,
                'branch_id' => 4,
                'status' => 'confirmed',
                'sum_value' => 4500,
            ],
            [
                'id' => 12,
                'record_id' => 12,
                'appointment_id' => 12,
                'time_start' => $day . ' 15:00:00',
                'time_end' => $day . ' 15:30:00',
                'doctor_id' => 9,
                'user_id' => 9,
                'patient_id' => 79,
                'branch_id' => 4,
                'status' => 'canceled',
                'date_canceled' => $day . ' 09:00:00',
                'sum_value' => 0,
            ],
        ];
    }

    /** Fact webhook does not include the schedule-record id. */
    /** @return list<array<string,mixed>> */
    private static function facts(): array
    {
        $day = date('Y-m-d');
        return [
            [
                'id' => 501,
                'patient_id' => 79,
                'doctor_id' => 9,
                'branch_id' => 4,
                'time_start' => $day . ' 11:00:00',
                'time_end' => $day . ' 12:00:00',
                'date' => $day,
                'status' => 'completed',
                'service_id' => 13,
                'sum_value' => 4500,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function payments(): array
    {
        return [
            [
                'id' => 543,
                'number' => '543',
                'value' => 1500,
                'amount' => 1500,
                'date' => date('d.m.Y'),
                'patient_id' => 79,
                'appointment_id' => 11,
                'record_id' => 11,
                'status' => 'paid',
                'object' => 'cashbox_paid',
            ],
        ];
    }
}
