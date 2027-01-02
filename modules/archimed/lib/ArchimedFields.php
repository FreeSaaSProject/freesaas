<?php
declare(strict_types=1);

/** Request fields[] and date helpers. Scope narrows what is asked from the gateway. */
final class ArchimedFields
{
    /** @return list<string> */
    public static function medcards(): array
    {
        $crm = [
            'id', 'last_name', 'first_name', 'middle_name', 'birthdate', 'gendertype',
            'creationdate', 'changedate', 'number', 'contacts',
        ];
        if (!ArchimedConfig::keepIdentity()) {
            return $crm;
        }
        return array_merge($crm, [
            'work_name', 'office_name', 'profession',
            'registration_address', 'residence_address', 'documents',
        ]);
    }

    /** @return list<string> */
    public static function talons(): array
    {
        return [
            'id', 'patient_id', 'number', 'patient_name', 'patient_phone', 'info',
            'begintime', 'endtime', 'date', 'datetime', 'status_id', 'status',
            'update_datetime', 'deleted', 'room_id', 'docs',
        ];
    }

    public static function dmyToYmd(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (preg_match('/^(\d{2})\.(\d{2})\.(\d{4})/', $raw, $m)) {
            return $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $raw)) {
            return substr($raw, 0, 10);
        }
        return '';
    }

    public static function ymdToDmy(string $ymd): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $ymd, $m)) {
            return $m[3] . '.' . $m[2] . '.' . $m[1];
        }
        return $ymd;
    }

    public static function tsFromDmyTime(string $date, string $time): int
    {
        $ymd = self::dmyToYmd($date);
        if ($ymd === '') {
            return 0;
        }
        $time = trim($time);
        if ($time === '') {
            $time = '00:00:00';
        }
        if (preg_match('/^\d{1,2}:\d{2}$/', $time)) {
            $time .= ':00';
        }
        $ts = strtotime($ymd . ' ' . $time);
        return $ts === false ? 0 : $ts;
    }

    /**
     * @param array<string,mixed> $row
     * @return array{phone:string,mail:string}
     */
    public static function contactsOf(array $row): array
    {
        $phone = '';
        $mail = '';
        foreach ((array)($row['contacts'] ?? []) as $c) {
            if (!is_array($c)) {
                continue;
            }
            $type = (string)($c['type_id'] ?? '');
            $val = trim((string)($c['valueclean'] ?? ''));
            if ($val === '') {
                $val = trim((string)($c['value'] ?? ''));
            }
            if ($val === '') {
                continue;
            }
            if (($type === '1' || $type === '2') && $phone === '') {
                $phone = $val;
            }
            if ($type === '3' && $mail === '') {
                $mail = $val;
            }
        }
        if ($phone === '') {
            $phone = trim((string)($row['phone'] ?? ''));
        }
        if ($mail === '') {
            $mail = trim((string)($row['email'] ?? ''));
        }
        return ['phone' => $phone, 'mail' => $mail];
    }

    /**
     * @param array<string,mixed> $row
     * @return array{serie:string,number:string,issued_by:string,issued_at:string,snils:string}
     */
    public static function documentsOf(array $row): array
    {
        $out = ['serie' => '', 'number' => '', 'issued_by' => '', 'issued_at' => '', 'snils' => ''];
        foreach ((array)($row['documents'] ?? []) as $doc) {
            if (!is_array($doc)) {
                continue;
            }
            $name = mb_strtolower((string)($doc['name'] ?? ''));
            $fields = [];
            foreach ((array)($doc['fields'] ?? []) as $f) {
                if (is_array($f)) {
                    $fields = $f;
                    break;
                }
            }
            if (str_contains($name, 'снилс') || str_contains($name, 'snils') || str_contains($name, 'пенсион')) {
                $out['snils'] = trim((string)($fields['number'] ?? ''));
                continue;
            }
            if (str_contains($name, 'паспорт') || str_contains($name, 'passport')) {
                $out['serie'] = trim((string)($fields['series'] ?? $fields['serie'] ?? ''));
                $out['number'] = trim((string)($fields['number'] ?? ''));
                $out['issued_by'] = trim((string)($fields['contentissuing'] ?? ''));
                $out['issued_at'] = self::dmyToYmd((string)($fields['dateissuing'] ?? ''));
            }
        }
        return $out;
    }

    /** ArchiMed 0 male / 1 female / 2 unknown → FreeSaaS 0/1 or null. */
    public static function gender($raw): ?int
    {
        $s = trim((string)$raw);
        if ($s === '0' || $s === '1') {
            return (int)$s;
        }
        return null;
    }

    /**
     * @param list<string> $fields
     * @param array<string,scalar|null> $extra
     */
    public static function query(array $fields, array $extra = []): string
    {
        $parts = [];
        foreach ($fields as $f) {
            $parts[] = 'fields[]=' . rawurlencode($f);
        }
        foreach ($extra as $k => $v) {
            if ($v === null) {
                continue;
            }
            $parts[] = rawurlencode((string)$k) . '=' . rawurlencode((string)$v);
        }
        return implode('&', $parts);
    }
}
