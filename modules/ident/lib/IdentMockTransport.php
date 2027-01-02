<?php
declare(strict_types=1);

/**
 * Stub PostTimeTable fixture for the official IDENT HTTP contract.
 * Names are invented. Busy slots have no patient — that is the published object.
 */
final class IdentMockTransport
{
    /** @return array{Doctors:list<array<string,mixed>>,Branches:list<array<string,mixed>>,Intervals:list<array<string,mixed>>} */
    public static function timetable(): array
    {
        $day = date('Y-m-d');
        $tz = date('P');
        return [
            'Doctors' => [
                ['Id' => 9, 'Name' => 'Петрова Анна Сергеевна'],
            ],
            'Branches' => [
                ['Id' => 4, 'Name' => 'Stub Clinic'],
            ],
            'Intervals' => [
                [
                    'DoctorId' => 9,
                    'BranchId' => 4,
                    'StartDateTime' => $day . 'T09:00:00' . $tz,
                    'LengthInMinutes' => 540,
                    'IsBusy' => 0,
                ],
                [
                    'DoctorId' => 9,
                    'BranchId' => 4,
                    'StartDateTime' => $day . 'T10:00:00' . $tz,
                    'LengthInMinutes' => 30,
                    'IsBusy' => 1,
                ],
                [
                    'DoctorId' => 9,
                    'BranchId' => 4,
                    'StartDateTime' => $day . 'T11:00:00' . $tz,
                    'LengthInMinutes' => 60,
                    'IsBusy' => 1,
                ],
                [
                    'DoctorId' => 9,
                    'BranchId' => 4,
                    'StartDateTime' => $day . 'T15:00:00' . $tz,
                    'LengthInMinutes' => 30,
                    'IsBusy' => 0,
                ],
            ],
        ];
    }
}
