<?php
declare(strict_types=1);

/** Date, sex, passport and query helpers for MEDODS API v2. */
final class MedodsFields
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

    public static function tsFromDateTime(string $date, string $time = ''): int
    {
        $ymd = self::toYmd($date);
        if ($ymd === '') {
            return 0;
        }
        $time = trim($time);
        if ($time === '') {
            $time = '00:00';
        }
        if (preg_match('/^\d{1,2}:\d{2}/', $time) !== 1) {
            $time = '00:00';
        }
        $ts = strtotime($ymd . ' ' . $time . ':00');
        return $ts === false ? 0 : $ts;
    }

    /** MEDODS male/female → FreeSaaS 1 male / 0 female / null. */
    public static function gender($raw): ?int
    {
        $s = strtolower(trim((string)$raw));
        if ($s === 'male' || $s === '1') {
            return 1;
        }
        if ($s === 'female' || $s === '2') {
            return 0;
        }
        return null;
    }

    public static function fullName(array $row): string
    {
        $last = trim((string)($row['surname'] ?? $row['lastname'] ?? ''));
        $first = trim((string)($row['name'] ?? $row['firstname'] ?? ''));
        $mid = trim((string)($row['secondName'] ?? $row['second_name'] ?? $row['patronymic'] ?? ''));
        $name = trim($last . ' ' . $first . ' ' . $mid);
        if ($name !== '') {
            return $name;
        }
        return trim((string)($row['title'] ?? ''));
    }

    /**
     * @param array<string,mixed> $row
     * @return array{serie:string,number:string,issued_by:string,issued_at:string,address:string}
     */
    public static function identityOf(array $row): array
    {
        $out = ['serie' => '', 'number' => '', 'issued_by' => '', 'issued_at' => '', 'address' => ''];
        $card = $row['idCard'] ?? null;
        if (is_array($card)) {
            $out['serie'] = trim((string)($card['series'] ?? ''));
            $out['number'] = trim((string)($card['number'] ?? ''));
            $out['issued_by'] = trim((string)($card['issuedBy'] ?? ''));
            $out['issued_at'] = self::toYmd((string)($card['issueDate'] ?? ''));
        }
        $addr = $row['address'] ?? null;
        if (is_array($addr)) {
            $bits = [];
            foreach (['index', 'country', 'region', 'area', 'city', 'street', 'house', 'building', 'flat'] as $k) {
                $v = trim((string)($addr[$k] ?? ''));
                if ($v !== '') {
                    $bits[] = $v;
                }
            }
            $out['address'] = implode(', ', $bits);
        } else {
            $out['address'] = trim((string)$addr);
        }
        return $out;
    }

    /** Drop passport, address, SNILS/INN unless identity scope is on. */
    public static function stripSensitive(array $row, bool $keepIdentity): array
    {
        unset($row['snils'], $row['inn'], $row['serviceCard']);
        if (!$keepIdentity) {
            unset($row['idCard'], $row['address']);
        }
        return $row;
    }

    public static function servicePrice(array $row): float
    {
        $price = $row['price'] ?? 0;
        return is_numeric($price) ? (float)$price : 0.0;
    }

    public static function isCanceledStatus(string $status): bool
    {
        return in_array($status, ['canceled_by_client', 'canceled_by_clinic', 'failed'], true);
    }

    public static function isArrivedStatus(string $status): bool
    {
        return in_array($status, ['arrived', 'serviced', 'billed', 'paid'], true);
    }
}
