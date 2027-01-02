<?php
declare(strict_types=1);

require_once __DIR__ . '/ImportExtensions.php';

/**
 * Data minimisation for the `pseudonymized` data mode (ImportDataMode): every row that enters through
 * `ImportApply::apply` is rebuilt from an ALLOWLIST before any repository or journal sees it.
 *
 * - Unknown keys are dropped (allowlist), so a new source field never leaks by default.
 * - Identifying keys (names, phone, email, address, passport, SNILS, INN, free text, login, bracelet) are in
 *   a hard denylist that no setting lifts; the only opt-in is `[import] keep_staff_names=1` for doctors.
 * - Identifiers become keyed pseudonyms (Pseudonymizer): the external id, the staff/client references and the
 *   client phone (so the same person from two sources still lands on one `base_clients` row).
 * - Birthday is generalised to the year (`YYYY-01-01`); visit/payment dates and sums stay (analytics needs them).
 * - Services are catalogue data, not personal data: they pass through an allowlist with their plain external id.
 *
 * The result carries `_ps = 1`; ImportApply then takes the pseudonymized branch of `applyClient/applyStaff/…`.
 */
final class ImportMinimizer
{
    /** Never copied into a minimised row, whatever the allowlist says. Lowercase. */
    public const DENY = [
        'name', 'surname', 'pname', 'firstname', 'first_name', 'lastname', 'last_name', 'patronymic', 'middle_name',
        'fio', 'full_name', 'phone', 'tel', 'telephone', 'mobile', 'email', 'mail', 'address', 'address_fact',
        'address_passport', 'passport', 'passport_serie', 'passport_number', 'passport_issued_by',
        'passport_issued_at', 'passport_birthday', 'snils', 'inn', 'notes', 'note', 'comment', 'comments',
        'notice', 'descr', 'description_text', 'login', 'password', 'token', 'bracelet', 'onec_bracelet',
    ];

    private const CLIENT_ALLOW = ['external_id', 'gender', 'enabled', 'birthday', 'promo_source_external_id'];
    private const STAFF_ALLOW = ['external_id', 'enabled', 'branch_external_id', 'position'];
    private const SERVICE_ALLOW = [
        'external_id', 'name', 'name_price', 'description', 'price', 'category', 'category_id', 'time_sec',
        'duration', 'type', 'type_id', 'enabled', 'descr_proc', 'is_material', 'unit_external_id',
        'type_external_id', 'category_external_id',
    ];
    private const PROCEDURE_ALLOW = [
        'external_id', 'dtstart', 'start', 'dtend', 'end', 'duration', 'time_sec', 'summ', 'amount', 'price',
        'summ_default', 'type', 'type_id', 'enabled', 'restored', 'id_branch', 'id_table', 'id_event_parent',
        'service_id', 'service_external_id', 'good_id', 'id_good', 'branch_external_id', 'cancelled',
    ];
    private const CASH_ALLOW = [
        'external_id', 'account_id', 'type_id', 'summ', 'amount', 'direction', 'dt', 'date', 'unconfirmed', '_refund',
        'branch_external_id', 'cancelled', 'pay_cash', 'pay_card', 'pay_certificate', 'pay_company', 'pay_other',
    ];
    private const SPLIT_ALLOW = [
        'type_id', 'procedure_type_id', 'supplier_id', 'summ', 'is_refund', 'dt_accrual_from', 'dt_accrual_to',
    ];

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed> minimised row (never contains a denied key); `_ps` = 1
     */
    public static function row(string $entity, array $row, string $source, string $tenant): array
    {
        $row = array_change_key_case($row, CASE_LOWER);
        $ext = trim((string)($row['external_id'] ?? ''));
        $out = ['_ps' => 1];

        switch ($entity) {
            case 'client':
                $out = self::copy($out, $row, self::CLIENT_ALLOW);
                if ($ext !== '') {
                    $out['external_id'] = self::extToken('patient_ext', $source, $tenant, $ext);
                }
                $phone = trim((string)($row['phone'] ?? $row['tel'] ?? ''));
                $norm = $phone !== '' ? Pseudonymizer::normalize('patient_phone', $phone) : '';
                $out['tel_token'] = $norm !== ''
                    ? Pseudonymizer::token('patient_phone', $norm)
                    : Pseudonymizer::token('patient_noid', $source . '|' . $tenant . '|' . $ext);
                $out['phone_tokens'] = $norm !== ''
                    ? Pseudonymizer::allTokens('patient_phone', $norm)
                    : Pseudonymizer::allTokens('patient_noid', $source . '|' . $tenant . '|' . $ext);
                $out['birthday'] = self::birthYear($row['birthday'] ?? null);
                break;

            case 'staff':
                $out = self::copy($out, $row, self::STAFF_ALLOW);
                if ($ext !== '') {
                    $out['external_id'] = self::extToken('staff_ext', $source, $tenant, $ext);
                }
                $label = Pseudonymizer::shortLabel((string)($out['external_id'] ?? Pseudonymizer::token('staff_noid', $source . '|' . $tenant . '|' . $ext)));
                $name = trim((string)($row['name'] ?? ''));
                $out['name'] = (ImportDataMode::keepStaffNames() && $name !== '') ? $name : ('Specialist ' . substr($label, 0, 6));
                $out['login'] = 'ps_' . $label;
                break;

            case 'service':
                $out = self::copy($out, $row, self::SERVICE_ALLOW, ['name']);
                if ($ext !== '') {
                    $out['external_id'] = $ext;
                }
                break;

            case 'procedure':
                $out = self::copy($out, $row, self::PROCEDURE_ALLOW);
                if ($ext !== '') {
                    $out['external_id'] = self::extToken('procedure_ext', $source, $tenant, $ext);
                }
                $client = self::firstRef($row, ['client_external_id', 'client_id', 'id_user']);
                if ($client !== '') {
                    $out['client_external_id'] = self::extToken('patient_ext', $source, $tenant, $client);
                }
                $staff = self::firstRef($row, ['staff_external_id', 'staff_id', 'operator_id', 'id_operator']);
                if ($staff !== '') {
                    $out['staff_external_id'] = self::extToken('staff_ext', $source, $tenant, $staff);
                }
                break;

            case 'cash_move':
                $out = self::copy($out, $row, self::CASH_ALLOW);
                if ($ext !== '') {
                    $out['external_id'] = self::extToken('cash_ext', $source, $tenant, $ext);
                }
                if (trim((string)($row['branch_external_id'] ?? '')) !== '') {
                    $out['branch_external_id'] = trim((string)$row['branch_external_id']);
                }
                if (is_array($row['splits'] ?? null)) {
                    $splits = [];
                    foreach ($row['splits'] as $s) {
                        if (is_array($s)) {
                            $splits[] = self::copy([], array_change_key_case($s, CASE_LOWER), self::SPLIT_ALLOW);
                        }
                    }
                    $out['splits'] = $splits;
                }
                break;

            default:
                if (ImportExtensions::has($entity)) {
                    $out = self::copy($out, $row, ImportExtensions::allowlist($entity));
                    if ($ext !== '') {
                        $out['external_id'] = ImportExtensions::isCatalogue($entity) ? $ext : self::extToken($entity . '_ext', $source, $tenant, $ext);
                    }
                    if (!ImportExtensions::isCatalogue($entity)) {
                        $client = self::firstRef($row, ['client_external_id']);
                        if ($client !== '') {
                            $out['client_external_id'] = self::extToken('patient_ext', $source, $tenant, $client);
                        }
                        $staff = self::firstRef($row, ['staff_external_id']);
                        if ($staff !== '') {
                            $out['staff_external_id'] = self::extToken('staff_ext', $source, $tenant, $staff);
                        }
                    }
                }
                break;
        }

        return self::assertClean($out, $entity);
    }

    /** Error text that can never carry a value from the row: class name + our own message codes only. */
    public static function redactError(Throwable $e): string
    {
        return 'exception:' . substr((string)preg_replace('/[^A-Za-z0-9_\\\\]/', '', get_class($e)), 0, 64);
    }

    /**
     * @param array<string,mixed> $out
     * @param array<string,mixed> $row
     * @param list<string> $allow
     * @param list<string> $permit allowlisted keys that are also in DENY and may be copied for this entity
     * @return array<string,mixed>
     */
    private static function copy(array $out, array $row, array $allow, array $permit = []): array
    {
        foreach ($allow as $key) {
            if (in_array($key, self::DENY, true) && !in_array($key, $permit, true)) {
                continue;
            }
            if (array_key_exists($key, $row) && !is_array($row[$key])) {
                $out[$key] = $row[$key];
            }
        }
        return $out;
    }

    private static function extToken(string $domain, string $source, string $tenant, string $ext): string
    {
        return Pseudonymizer::token($domain, $source . '|' . $tenant . '|' . $ext);
    }

    /** @param list<string> $keys */
    private static function firstRef(array $row, array $keys): string
    {
        foreach ($keys as $k) {
            $v = trim((string)($row[$k] ?? ''));
            if ($v !== '' && $v !== '0') {
                return $v;
            }
        }
        return '';
    }

    /** Generalise a birth date to `YYYY-01-01` (null when absent/implausible). */
    private static function birthYear($raw): ?string
    {
        $s = trim((string)($raw ?? ''));
        if ($s === '' || $s === '0000-00-00') {
            return null;
        }
        $ts = ctype_digit($s) ? (int)$s : strtotime($s);
        if ($ts === false || $ts === 0) {
            return null;
        }
        $y = (int)date('Y', $ts);
        return ($y >= 1900 && $y <= (int)date('Y')) ? sprintf('%04d-01-01', $y) : null;
    }

    /**
     * Defence in depth: a minimised row never holds a denied key. Exceptions: `name` of a service (catalogue)
     * and the staff `name` / generated `login` (pseudonym, or the explicit keep_staff_names opt-in).
     *
     * @param array<string,mixed> $out
     * @return array<string,mixed>
     */
    private static function assertClean(array $out, string $entity): array
    {
        $permit = $entity === 'staff' ? ['name', 'login'] : ($entity === 'service' ? ['name'] : []);
        foreach (array_keys($out) as $key) {
            $k = strtolower((string)$key);
            if (in_array($k, self::DENY, true) && !in_array($k, $permit, true)) {
                throw new LogicException('minimizer produced a denied key');
            }
        }
        return $out;
    }
}
