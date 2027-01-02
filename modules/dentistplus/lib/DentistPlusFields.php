<?php
declare(strict_types=1);

/** Date, sex, passport and query helpers for the Dentist Plus partner API. */
final class DentistPlusFields
{
    public static function query(array $extra = []): string
    {
        $parts = [];
        foreach ($extra as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            if (is_array($v)) {
                foreach ($v as $item) {
                    $parts[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$item);
                }
                continue;
            }
            $parts[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
        }
        return implode('&', $parts);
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
        $ts = strtotime($raw);
        return $ts === false ? 0 : $ts;
    }

    /** Partner API male/female → FreeSaaS 1 male / 0 female / null. */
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
            return 'male';
        }
        if ($g === 0) {
            return 'female';
        }
        return 'male';
    }

    public static function fullName(array $row): string
    {
        $last = trim((string)($row['lname'] ?? $row['lastname'] ?? ''));
        $first = trim((string)($row['fname'] ?? $row['firstname'] ?? ''));
        $mid = trim((string)($row['mname'] ?? $row['patronymic'] ?? ''));
        $name = trim($last . ' ' . $first . ' ' . $mid);
        if ($name !== '') {
            return $name;
        }
        return trim((string)($row['name'] ?? $row['title'] ?? ''));
    }

    /**
     * @param array<string,mixed> $row
     * @return array{serie:string,number:string,issued_by:string,issued_at:string,address:string}
     */
    public static function identityOf(array $row): array
    {
        return [
            'serie' => trim((string)($row['passport_series'] ?? '')),
            'number' => trim((string)($row['passport'] ?? '')),
            'issued_by' => trim((string)($row['passport_given_by'] ?? '')),
            'issued_at' => self::toYmd((string)($row['passport_issue_date'] ?? '')),
            'address' => trim((string)($row['address'] ?? '')),
        ];
    }

    /** Drop passport, address and identity extras unless identity scope is on. */
    public static function stripSensitive(array $row, bool $keepIdentity): array
    {
        unset(
            $row['snils'],
            $row['iin'],
            $row['representative_passport'],
            $row['representative_fio'],
            $row['representative_phone'],
            $row['representative_address']
        );
        if (!$keepIdentity) {
            unset(
                $row['passport'],
                $row['passport_series'],
                $row['passport_issue_date'],
                $row['passport_given_by'],
                $row['passport_dep_code'],
                $row['address']
            );
        }
        return $row;
    }

    public static function visitCancelled(array $row): bool
    {
        if (!empty($row['is_cancelled']) || (string)($row['is_cancelled'] ?? '') === 'true') {
            return true;
        }
        $status = strtolower(trim((string)($row['status'] ?? '')));
        return $status === 'did_not_come';
    }

    public static function visitArrived(array $row): bool
    {
        $status = strtolower(trim((string)($row['status'] ?? '')));
        return in_array($status, ['came', 'in_chair'], true);
    }

    public static function nestedId($value): string
    {
        if (is_array($value)) {
            return trim((string)($value['id'] ?? ''));
        }
        return trim((string)$value);
    }
}
