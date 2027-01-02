<?php
declare(strict_types=1);

/** Date, sex, passport and query helpers for Crm Exchange API 2.1. */
final class SqnsFields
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

    public static function ymdToApi(string $ymd): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m)) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        return $ymd;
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

    /** SQNS 1 male / 2 female / 0 unknown → FreeSaaS 1 male / 0 female / null. */
    public static function gender($raw): ?int
    {
        $s = trim((string)$raw);
        if ($s === '1') {
            return 1;
        }
        if ($s === '2') {
            return 0;
        }
        return null;
    }

    public static function fullName(array $row): string
    {
        $last = trim((string)($row['lastname'] ?? ''));
        $first = trim((string)($row['firstname'] ?? ''));
        $mid = trim((string)($row['patronymic'] ?? ''));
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
        $out = ['serie' => '', 'number' => '', 'issued_by' => '', 'issued_at' => '', 'address' => ''];
        $pass = $row['passportData'] ?? null;
        if (is_array($pass)) {
            $out['serie'] = trim((string)($pass['serialDocument'] ?? $pass['series'] ?? ''));
            $out['number'] = trim((string)($pass['numberDocument'] ?? $pass['number'] ?? ''));
            $out['issued_by'] = trim((string)($pass['issuingAuthority'] ?? ''));
            $out['issued_at'] = self::toYmd((string)($pass['dateOfIssue'] ?? ''));
        } else {
            $raw = trim((string)$pass);
            if ($raw !== '' && preg_match('/^(\d{2}\s?\d{2}|\d{4})\s+(\d{6})$/u', $raw, $m)) {
                $out['serie'] = $m[1];
                $out['number'] = $m[2];
            } elseif ($raw !== '') {
                $out['number'] = $raw;
            }
        }
        $med = $row['medicalClientData'] ?? null;
        if (is_array($med) && $out['serie'] === '' && $out['number'] === '') {
            $out['serie'] = trim((string)($med['serialDocument'] ?? ''));
            $out['number'] = trim((string)($med['numberDocument'] ?? ''));
            $out['issued_by'] = trim((string)($med['issuingAuthority'] ?? ''));
            $out['issued_at'] = self::toYmd((string)($med['dateOfIssue'] ?? ''));
        }
        $out['address'] = trim((string)($row['address'] ?? ''));
        return $out;
    }

    /** Drop passport, address and clinical extras unless identity scope is on. */
    public static function stripSensitive(array $row, bool $keepIdentity): array
    {
        unset($row['medicalClientData']);
        if (!$keepIdentity) {
            unset($row['passportData'], $row['address']);
        }
        return $row;
    }

    public static function servicePrice(array $row): float
    {
        $price = $row['price'] ?? null;
        if (is_array($price) && isset($price['range'][0])) {
            return (float)$price['range'][0];
        }
        if (is_numeric($price)) {
            return (float)$price;
        }
        return (float)($row['paySum'] ?? 0);
    }
}
