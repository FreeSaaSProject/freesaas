<?php
declare(strict_types=1);

/**
 * Stub web-script journal for Adenta Professional.
 * Macros follow the vendor examples; names and phones are invented.
 */
final class AdentaMockTransport
{
    /** @return array{patients:list<array<string,mixed>>,visits:list<array<string,mixed>>,payments:list<array<string,mixed>>} */
    public static function emptySnapshot(): array
    {
        return ['patients' => [], 'visits' => [], 'payments' => []];
    }

    /** @return array{patients:list<array<string,mixed>>,visits:list<array<string,mixed>>,payments:list<array<string,mixed>>} */
    public static function snapshot(): array
    {
        $day = date('Y-m-d');
        return [
            'patients' => [
                [
                    'id' => '79',
                    'journal' => 'patients',
                    'action' => 1,
                    'name' => 'Сидоров Иван Петрович',
                    'phone' => '+7(900)000-00-79',
                    'email' => 'ivan@example.test',
                ],
                [
                    'id' => '80',
                    'journal' => 'patients',
                    'action' => 1,
                    'name' => 'Безтелефона Мария',
                    'phone' => '',
                    'email' => '',
                ],
            ],
            'visits' => [
                [
                    'id' => '10',
                    'journal' => 'visits',
                    'action' => 1,
                    'date' => $day . ' 10:00:00',
                    'doctor' => 'Петрова Анна Сергеевна',
                    'name' => 'Сидоров Иван Петрович',
                    'phone' => '+7(900)000-00-79',
                    'total' => 0,
                    'patient_id' => '79',
                ],
                [
                    'id' => '11',
                    'journal' => 'visits',
                    'action' => 1,
                    'date' => $day . ' 11:00:00',
                    'doctor' => 'Петрова Анна Сергеевна',
                    'name' => 'Сидоров Иван Петрович',
                    'phone' => '+7(900)000-00-79',
                    'total' => 4500,
                    'patient_id' => '79',
                ],
                [
                    'id' => '12',
                    'journal' => 'visits',
                    'action' => 3,
                    'date' => $day . ' 15:00:00',
                    'doctor' => 'Петрова Анна Сергеевна',
                    'name' => 'Сидоров Иван Петрович',
                    'phone' => '+7(900)000-00-79',
                    'total' => 0,
                    'patient_id' => '79',
                    'deleted' => true,
                ],
            ],
            'payments' => [
                [
                    'id' => '543',
                    'journal' => 'payments',
                    'action' => 1,
                    'date' => $day,
                    'amount' => 1500,
                    'patient_id' => '79',
                    'name' => 'Сидоров Иван Петрович',
                    'phone' => '+7(900)000-00-79',
                ],
            ],
        ];
    }
}
