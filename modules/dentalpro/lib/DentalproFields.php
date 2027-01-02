<?php
declare(strict_types=1);

/** Date, sex, passport and form helpers for the DentalPRO draft contract. */
final class DentalproFields
{
    public static function form(array $extra = []): string
    {
        $parts = [];
        foreach ($extra as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            if (is_array($v)) {
                $parts[] = rawurlencode((string)$k) . '=' . rawurlencode((string)json_encode($v, JSON_UNESCAPED_UNICODE));
                continue;
            }
            $parts[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
        }
        return implode('&', $parts);
    }

    /** Request dates: DD.MM.YYYY. Live clinic may prefer YYYY-MM-DD — confirm on first soak. */
    public static function toDmy(string $raw): string
    {
        $ymd = self::toYmd($raw);
        if ($ymd === '') {
            return '';
        }
        $parts = explode('-', $ymd);
        return $parts[2] . '.' . $parts[1] . '.' . $parts[0];
    }

    public static function toYmd(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $raw, $m)) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})/', $raw, $m)) {
            return $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        $ts = strtotime($raw);
        return $ts === false ? '' : date('Y-m-d', $ts);
    }

    public static function tsFromDatetime(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 0;
        }
        if (ctype_digit($raw) && strlen($raw) >= 10) {
            return (int)$raw;
        }
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?/', $raw, $m)) {
            $h = $m[4] ?? '00';
            $i = $m[5] ?? '00';
            $s = $m[6] ?? '00';
            $ts = strtotime($m[3] . '-' . $m[2] . '-' . $m[1] . ' ' . $h . ':' . $i . ':' . $s);
            return $ts === false ? 0 : $ts;
        }
        $ts = strtotime($raw);
        return $ts === false ? 0 : $ts;
    }

    /** 1 male / 2 female (also 0 / male / female) → FreeSaaS 1 male / 0 female / null. */
    public static function gender($raw): ?int
    {
        $s = strtolower(trim((string)$raw));
        if ($s === 'male' || $s === '1' || $s === 'm') {
            return 1;
        }
        if ($s === 'female' || $s === '0' || $s === '2' || $s === 'f') {
            return 0;
        }
        return null;
    }

    public static function genderApi($raw): string
    {
        $g = self::gender($raw);
        if ($g === 1) {
            return '1';
        }
        if ($g === 0) {
            return '2';
        }
        return '1';
    }

    public static function fullName(array $row): string
    {
        $last = trim((string)($row['last_name'] ?? $row['lname'] ?? $row['lastname'] ?? $row['surname'] ?? ''));
        $first = trim((string)($row['first_name'] ?? $row['fname'] ?? $row['firstname'] ?? ''));
        $mid = trim((string)($row['third_name'] ?? $row['mname'] ?? $row['patronymic'] ?? $row['middle_name'] ?? ''));
        $name = trim($last . ' ' . $first . ' ' . $mid);
        if ($name !== '') {
            return $name;
        }
        return trim((string)($row['name'] ?? $row['title'] ?? $row['patient_name'] ?? $row['fio'] ?? ''));
    }

    public static function phoneOf(array $row): string
    {
        foreach (['mobile', 'phone', 'patient_phone', 'patient_mobile', 'tel'] as $key) {
            $v = trim((string)($row[$key] ?? ''));
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /**
     * @param array<string,mixed> $row
     * @return array{serie:string,number:string,issued_by:string,issued_at:string,address:string}
     */
    public static function identityOf(array $row): array
    {
        $serie = '';
        $number = '';
        $issuedBy = '';
        $issuedAt = '';
        $docs = $row['documents'] ?? null;
        if (is_array($docs)) {
            $first = $docs;
            if (array_is_list($docs) && isset($docs[0]) && is_array($docs[0])) {
                $first = $docs[0];
            }
            $serie = trim((string)($first['series'] ?? $first['serie'] ?? $first['passport_series'] ?? ''));
            $number = trim((string)($first['number'] ?? $first['passport'] ?? ''));
            $issuedBy = trim((string)($first['issued_by'] ?? $first['given_by'] ?? ''));
            $issuedAt = self::toYmd((string)($first['date'] ?? $first['issued_at'] ?? ''));
        }
        $address = '';
        if (is_array($row['address'] ?? null)) {
            $address = trim((string)($row['address']['fullAddress'] ?? $row['address']['full_address'] ?? ''));
            if ($address === '') {
                $bits = [];
                foreach (['city', 'street', 'house', 'building', 'flat'] as $k) {
                    $v = trim((string)($row['address'][$k] ?? ''));
                    if ($v !== '') {
                        $bits[] = $v;
                    }
                }
                $address = implode(', ', $bits);
            }
        } else {
            $address = trim((string)($row['address'] ?? ''));
        }
        return [
            'serie' => $serie,
            'number' => $number,
            'issued_by' => $issuedBy,
            'issued_at' => $issuedAt,
            'address' => $address,
        ];
    }

    /** Drop passport, address and identity extras unless identity scope is on. */
    public static function stripSensitive(array $row, bool $keepIdentity): array
    {
        unset(
            $row['inn'],
            $row['snils'],
            $row['enp'],
            $row['job_place'],
            $row['job_profession'],
            $row['job_position']
        );
        if (!$keepIdentity) {
            unset(
                $row['documents'],
                $row['address'],
                $row['birth_place'],
                $row['is_foreign_document']
            );
        }
        return $row;
    }

    public static function visitCancelled(array $row): bool
    {
        if (trim((string)($row['date_canceled'] ?? $row['date_cancelled'] ?? '')) !== '') {
            return true;
        }
        $status = strtolower(trim((string)($row['status'] ?? '')));
        if (in_array($status, ['canceled', 'cancelled', 'cancel', 'deleted'], true)) {
            return true;
        }
        $statusId = (string)($row['status_id'] ?? '');
        return $statusId === 'canceled' || $statusId === 'cancelled';
    }

    public static function visitArrived(array $row): bool
    {
        if (trim((string)($row['date_completed'] ?? '')) !== '') {
            return true;
        }
        $status = strtolower(trim((string)($row['status'] ?? '')));
        return in_array($status, ['completed', 'came', 'arrived', 'done', 'closed', 'visited'], true);
    }

    public static function nestedId($value): string
    {
        if (is_array($value)) {
            return trim((string)($value['id'] ?? $value['patient_id'] ?? $value['user_id'] ?? $value['doctor_id'] ?? ''));
        }
        return trim((string)$value);
    }

    public static function appointmentId(array $row): string
    {
        return trim((string)($row['record_id'] ?? $row['appointment_id'] ?? $row['id'] ?? ''));
    }

    public static function doctorId(array $row): string
    {
        $id = self::nestedId($row['doctor_id'] ?? $row['user_id'] ?? $row['doctor'] ?? '');
        return $id === '0' ? '' : $id;
    }

    public static function patientId(array $row): string
    {
        $id = self::nestedId($row['patient_id'] ?? $row['patient'] ?? '');
        return $id === '0' ? '' : $id;
    }

    /**
     * Match a visit fact to a schedule record. Facts do not carry the record id.
     *
     * @param array<string,mixed> $record
     * @param list<array<string,mixed>> $facts
     */
    public static function factForRecord(array $record, array $facts): ?array
    {
        $patient = self::patientId($record);
        $doctor = self::doctorId($record);
        $day = self::toYmd((string)($record['time_start'] ?? $record['date'] ?? ''));
        $start = self::tsFromDatetime((string)($record['time_start'] ?? ''));
        foreach ($facts as $fact) {
            if ($patient !== '' && self::patientId($fact) !== $patient) {
                continue;
            }
            if ($doctor !== '' && self::doctorId($fact) !== '' && self::doctorId($fact) !== $doctor) {
                continue;
            }
            $factDay = self::toYmd((string)($fact['time_start'] ?? $fact['date'] ?? ''));
            if ($day !== '' && $factDay !== '' && $factDay !== $day) {
                continue;
            }
            $factStart = self::tsFromDatetime((string)($fact['time_start'] ?? ''));
            if ($start > 0 && $factStart > 0 && abs($factStart - $start) > 900) {
                continue;
            }
            return $fact;
        }
        return null;
    }
}
