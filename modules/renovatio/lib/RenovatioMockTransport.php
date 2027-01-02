<?php
declare(strict_types=1);

/** Stub JSON replies built from the public Renovatio API examples, with invented names and phones. */
final class RenovatioMockTransport
{
    /**
     * @param array<string,mixed>|null $body
     * @return array{ok:bool,http:int,json:mixed,raw:string,error?:string}
     */
    public static function request(string $method, string $path, ?array $body = null): array
    {
        unset($method);
        $path = ltrim($path, '/');
        $v2 = false;
        if (str_starts_with($path, 'v2/')) {
            $v2 = true;
            $path = substr($path, 3);
        }
        $json = self::route($path, $body ?? [], $v2);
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
    private static function route(string $method, array $body, bool $v2): array
    {
        $ok = static function ($data): array {
            return ['error' => 0, 'data' => $data];
        };
        if ($method === 'getUsers') {
            return $ok(self::doctors());
        }
        if ($method === 'getClinics') {
            return $ok(self::clinics());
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
        if ($method === 'getAppointments') {
            $rows = $v2 ? self::appointmentsV2() : self::appointmentsV1();
            return $ok($rows);
        }
        if ($method === 'getAppointment') {
            $id = (int)($body['id'] ?? $body['appointment_id'] ?? 0);
            foreach (self::appointmentsV1() as $row) {
                if ((int)($row['id'] ?? 0) === $id) {
                    return $ok($row);
                }
            }
            return ['error' => 1, 'data' => ['code' => 404, 'desc' => 'appointment not found']];
        }
        if ($method === 'getAppointmentServices') {
            return $ok([
                ['appointment_id' => 11, 'service_id' => 13, 'title' => 'Гигиена', 'count' => 1, 'price' => 4500],
            ]);
        }
        if ($method === 'createAppointment') {
            return $ok(['id' => 4401]);
        }
        if ($method === 'cancelAppointment' || $method === 'confirmAppointment') {
            return $ok(['result' => true]);
        }
        if ($method === 'getSchedule' || $method === 'getSchedulePeriods') {
            $from = RenovatioFields::toYmd((string)($body['date_from'] ?? date('Y-m-d')));
            $to = RenovatioFields::toYmd((string)($body['date_to'] ?? $from));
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
                    'clinic_id' => 4,
                    'date' => $day,
                    'time_start' => $day . ' 09:00:00',
                    'time_end' => $day . ' 18:00:00',
                ];
                $cursor = strtotime('+1 day', $cursor);
            }
            return $ok($rows);
        }
        if ($method === 'getInvoices') {
            return $ok(self::invoices());
        }
        if ($method === 'createInvoice' || $method === 'createPayment') {
            return $ok(['id' => 8801] + $body);
        }
        return ['error' => 1, 'data' => ['code' => 404, 'desc' => 'unknown method']];
    }

    /** @return list<array<string,mixed>> */
    private static function clinics(): array
    {
        return [
            ['id' => 4, 'title' => 'Stub Clinic', 'address' => 'ул. Примерная, 1', 'phone' => '+7(000)000-00-01'],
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
                'last_name' => 'Сидоров',
                'first_name' => 'Иван',
                'third_name' => 'Петрович',
                'mobile' => '+7(900)000-00-79',
                'phone' => '',
                'email' => 'ivan@example.test',
                'gender' => 1,
                'birth_date' => '12.03.1988',
                'address' => ['fullAddress' => 'ул. Тестовая, 2'],
                'documents' => [['series' => '4500', 'number' => '123456', 'issued_by' => 'ОВД', 'date' => '15.01.2010']],
                'is_deleted' => false,
            ],
            [
                'patient_id' => 80,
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
    private static function appointmentsV2(): array
    {
        return [
            ['appointment_id' => 10, 'user_id' => 9, 'patient_id' => 79, 'status' => 'confirmed'],
            ['appointment_id' => 11, 'user_id' => 9, 'patient_id' => 79, 'status' => 'completed'],
            ['appointment_id' => 12, 'user_id' => 9, 'patient_id' => 79, 'status' => 'canceled'],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function appointmentsV1(): array
    {
        $day = date('Y-m-d');
        return [
            [
                'id' => 10,
                'appointment_id' => 10,
                'time_start' => $day . ' 10:00:00',
                'time_end' => $day . ' 10:30:00',
                'doctor_id' => 9,
                'user_id' => 9,
                'patient_id' => 79,
                'clinic_id' => 4,
                'status' => 'confirmed',
                'last_comment' => 'Stub visit',
                'sum_value' => 1500,
            ],
            [
                'id' => 11,
                'appointment_id' => 11,
                'time_start' => $day . ' 11:00:00',
                'time_end' => $day . ' 12:00:00',
                'doctor_id' => 9,
                'user_id' => 9,
                'patient_id' => 79,
                'clinic_id' => 4,
                'status' => 'completed',
                'date_completed' => $day . ' 12:00:00',
                'sum_value' => 4500,
            ],
            [
                'id' => 12,
                'appointment_id' => 12,
                'time_start' => $day . ' 15:00:00',
                'time_end' => $day . ' 15:30:00',
                'doctor_id' => 9,
                'user_id' => 9,
                'patient_id' => 79,
                'clinic_id' => 4,
                'status' => 'canceled',
                'date_canceled' => $day . ' 09:00:00',
                'sum_value' => 0,
            ],
        ];
    }

    /** @return list<array<string,mixed>> */
    private static function invoices(): array
    {
        return [
            [
                'id' => 543,
                'number' => '543',
                'value' => 1500,
                'date' => date('d.m.Y'),
                'patient_id' => 79,
                'appointment_id' => 11,
                'status' => 'paid',
                'payment_type' => 1,
            ],
        ];
    }
}
