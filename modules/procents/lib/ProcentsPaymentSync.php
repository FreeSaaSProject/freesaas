<?php
declare(strict_types=1);

/**
 * Eager upsert of commission totals into base_payments (oper «% МЕСЯЦ YYYY»):
 * current calendar month plus the previous one (payroll is often closed on the 1st).
 * Older months are never rewritten; a previous-month line that is already signed/accepted stays frozen.
 */
final class ProcentsPaymentSync
{
    /** @var array<int,string> */
    private const MONTH_RU = [
        1 => 'ЯНВАРЬ',
        2 => 'ФЕВРАЛЬ',
        3 => 'МАРТ',
        4 => 'АПРЕЛЬ',
        5 => 'МАЙ',
        6 => 'ИЮНЬ',
        7 => 'ИЮЛЬ',
        8 => 'АВГУСТ',
        9 => 'СЕНТЯБРЬ',
        10 => 'ОКТЯБРЬ',
        11 => 'НОЯБРЬ',
        12 => 'ДЕКАБРЬ',
    ];

    public static function isAvailable(): bool
    {
        return ModuleManager::isEnabled('payments')
            && class_exists('PaymentsRepository', false)
            && Database::tableExists('base_payments');
    }

    /** cfg/modules/payments.ini → auto_procent_accrual (default on). */
    public static function isAutoEnabled(): bool
    {
        return (string)Config::get('payments', 'auto_procent_accrual', '1') === '1';
    }

    /**
     * Compute current + previous month reports and upsert payment rows (for /payments eager sync).
     * Returns the current-month result.
     *
     * @return array{synced:bool,sum:float,payment_id:int|null,label:string}
     */
    public static function syncStaffCurrentMonth(int $userId): array
    {
        $empty = ['synced' => false, 'sum' => 0.0, 'payment_id' => null, 'label' => ''];
        if ($userId < 1 || !self::isAutoEnabled() || !self::isAvailable()) {
            return $empty;
        }
        if (self::isDayPayBlocked($userId)) {
            return $empty;
        }
        if (!ModuleManager::isEnabled('procents') || !class_exists('ProcentsRepository', false)) {
            return $empty;
        }
        return self::syncFromReportMode($userId, self::windowReport($userId), true);
    }

    /**
     * Upsert accrual for the calendar current month.
     *
     * @return int|null payment id, or null when skipped / unavailable
     */
    public static function upsertCurrentMonth(int $userId, float $sum): ?int
    {
        return self::upsertMonth($userId, (int)date('Y'), (int)date('n'), $sum);
    }

    /**
     * Upsert «% МЕСЯЦ YYYY» for one month. $past = the previous calendar month: a signed/accepted
     * line is left untouched and no empty (0) line is created.
     *
     * @return int|null payment id, or null when skipped / unavailable
     */
    private static function upsertMonth(int $userId, int $year, int $month, float $sum, bool $locked = true, bool $past = false): ?int
    {
        if ($userId < 1 || !self::isAutoEnabled() || !self::isAvailable()) {
            return null;
        }
        if (self::isDayPayBlocked($userId)) {
            return null;
        }
        if (!$locked || !class_exists('DayPayroll', false)) {
            return self::upsertMonthUnlocked($userId, $year, $month, $sum, $past);
        }
        // null from withUserLock means lock busy — skip rather than race-insert.
        return DayPayroll::withUserLock('msync', $userId, 10, static function () use ($userId, $year, $month, $sum, $past): ?int {
            return self::upsertMonthUnlocked($userId, $year, $month, $sum, $past);
        });
    }

    private static function upsertMonthUnlocked(int $userId, int $y, int $m, float $sum, bool $past = false): ?int
    {
        $descr = self::monthDescr($y, $m);
        $accrualKey = self::monthAccrualKey($y, $m);
        $monthStart = (int)mktime(0, 0, 0, $m, 1, $y);
        $monthEnd = (int)mktime(23, 59, 59, $m, (int)date('t', $monthStart), $y);
        $dt = (int)mktime(0, 0, 0, $m, (int)date('t', $monthStart), $y);
        $sumRounded = round($sum);

        $existing = self::findSyncedRow($userId, $descr, $monthStart, $monthEnd, $accrualKey);
        if ($past) {
            if ($existing !== null && ((int)($existing['admin_signed'] ?? 0) > 0 || (int)($existing['accept_user'] ?? 0) > 0)) {
                return (int)$existing['id'];
            }
            if ($existing === null && $sumRounded <= 0) {
                return null;
            }
        }
        if ($existing !== null) {
            $id = (int)$existing['id'];
            if ((float)$existing['sum'] == $sumRounded
                && (int)$existing['dt'] === $dt
                && (string)$existing['descr'] === $descr
            ) {
                return $id;
            }
            PaymentsRepository::update($id, [
                'user_id' => $userId,
                'dt' => $dt,
                'descr' => $descr,
                'direction' => 1,
                'sum' => $sumRounded,
                'account' => 0,
                'comment_id' => (int)($existing['comment_id'] ?? 0),
                'is_partner' => (int)($existing['is_partner'] ?? 0),
                'admin_inworked' => (int)($existing['admin_inworked'] ?? 0),
                'dt_admin_inworked' => (int)($existing['dt_admin_inworked'] ?? 0),
                'admin_signed' => (int)($existing['admin_signed'] ?? 0),
                'dt_admin_signed' => (int)($existing['dt_admin_signed'] ?? 0),
                'accept_user' => (int)($existing['accept_user'] ?? 0),
                'dt_accept' => (int)($existing['dt_accept'] ?? 0),
            ]);
            return $id;
        }

        try {
            return PaymentsRepository::create([
                'user_id' => $userId,
                'dt' => $dt,
                'descr' => $descr,
                'direction' => 1,
                'sum' => $sumRounded,
                'account' => 0,
                'dt_create' => time(),
                'user_signed' => Auth::userId() > 0 ? Auth::userId() : $userId,
                'comment_id' => 0,
                'is_partner' => 0,
                'admin_inworked' => 0,
                'dt_admin_inworked' => 0,
                'admin_signed' => 0,
                'dt_admin_signed' => 0,
                'accept_user' => 0,
                'dt_accept' => 0,
                'movement_linked' => 0,
                'accrual_key' => $accrualKey,
            ]);
        } catch (Throwable $e) {
            $msg = $e->getMessage();
            if (stripos($msg, 'Duplicate') === false && stripos($msg, '1062') === false
                && (string)$e->getCode() !== '23000'
            ) {
                throw $e;
            }
            $again = self::findSyncedRow($userId, $descr, $monthStart, $monthEnd, $accrualKey);
            return $again !== null ? (int)$again['id'] : null;
        }
    }

    /**
     * Sync current month from an already-built report (no second full calculation).
     *
     * @param array{periods?:list<array<string,mixed>>} $report
     * @return array{synced:bool,sum:float,payment_id:int|null,label:string}
     */
    public static function syncFromReport(int $userId, array $report): array
    {
        return self::syncFromReportMode($userId, $report, true);
    }

    /**
     * Same as syncStaffCurrentMonth but without DayPayroll user lock — for callers that already hold it
     * (DayPayroll day/sync paths for PAY_MONTHLY_NO_CALENDAR roles).
     *
     * @return array{synced:bool,sum:float,payment_id:int|null,label:string}
     */
    public static function syncStaffCurrentMonthUnlocked(int $userId): array
    {
        $empty = ['synced' => false, 'sum' => 0.0, 'payment_id' => null, 'label' => ''];
        if ($userId < 1 || !self::isAutoEnabled() || !self::isAvailable()) {
            return $empty;
        }
        if (!ModuleManager::isEnabled('procents') || !class_exists('ProcentsRepository', false)) {
            return $empty;
        }
        return self::syncFromReportMode($userId, self::windowReport($userId), false);
    }

    /**
     * Reports for the sync window: previous + current calendar month merged into one periods list.
     *
     * @return array{periods:list<array<string,mixed>>}
     */
    private static function windowReport(int $userId): array
    {
        $prevTs = (int)mktime(0, 0, 0, (int)date('n') - 1, 1, (int)date('Y'));
        $prev = ProcentsRepository::report($userId, (int)date('Y', $prevTs), (int)date('n', $prevTs));
        $cur = ProcentsRepository::report($userId, (int)date('Y'), (int)date('n'));
        return ['periods' => array_merge($prev['periods'] ?? [], $cur['periods'] ?? [])];
    }

    /** Day payroll (PAY_DAILY) owns the line, except roles flagged PAY_MONTHLY_NO_CALENDAR. */
    private static function isDayPayBlocked(int $userId): bool
    {
        if (!class_exists('DayPayroll', false) || !DayPayroll::isDailyPayStaff($userId)) {
            return false;
        }
        return !DayPayroll::isNoCalendarPercentStaff($userId);
    }

    /**
     * @param array{periods?:list<array<string,mixed>>} $report
     * @return array{synced:bool,sum:float,payment_id:int|null,label:string}
     */
    private static function syncFromReportMode(int $userId, array $report, bool $locked): array
    {
        $empty = ['synced' => false, 'sum' => 0.0, 'payment_id' => null, 'label' => ''];
        if ($userId < 1 || !self::isAutoEnabled() || !self::isAvailable()) {
            return $empty;
        }
        $label = date('Y-m');
        $prevTs = (int)mktime(0, 0, 0, (int)date('n') - 1, 1, (int)date('Y'));
        $prevLabel = date('Y-m', $prevTs);
        $sum = null;
        $prevSum = null;
        foreach ($report['periods'] ?? [] as $period) {
            $periodLabel = (string)($period['label'] ?? '');
            if ($periodLabel === $label) {
                $sum = (float)($period['total'] ?? 0);
            } elseif ($periodLabel === $prevLabel) {
                $prevSum = (float)($period['total'] ?? 0);
            }
        }
        if ($prevSum !== null) {
            // Previous month: payroll is often closed on the 1st, so keep that line fresh too.
            self::upsertMonth($userId, (int)date('Y', $prevTs), (int)date('n', $prevTs), $prevSum, $locked, true);
        }
        if ($sum === null) {
            // Current month not in range (no activity) — still upsert 0 only if we already have a row? Plan: leave SUM=0.
            // Without a period, skip creating empty noise for staff with no data this month.
            return $empty;
        }
        $paymentId = self::upsertMonth($userId, (int)date('Y'), (int)date('n'), $sum, $locked);
        return [
            'synced' => $paymentId !== null,
            'sum' => round($sum),
            'payment_id' => $paymentId,
            'label' => $label,
        ];
    }

    public static function monthDescr(int $year, int $month): string
    {
        $name = self::MONTH_RU[$month] ?? (string)$month;
        return '% ' . $name . ' ' . $year;
    }

    public static function monthAccrualKey(int $year, int $month): string
    {
        return sprintf('month:%04d-%02d', $year, $month);
    }

    /**
     * @return array<string,mixed>|null
     */
    private static function findSyncedRow(
        int $userId,
        string $descr,
        int $monthStart,
        int $monthEnd,
        string $accrualKey = ''
    ): ?array {
        if ($accrualKey !== '' && Database::columnExists('base_payments', 'ACCRUAL_KEY')) {
            $st = Database::pdo()->prepare(
                'SELECT ID AS id, ID_USER AS user_id, DT AS dt, DESCR AS descr,
                        DIRECTION AS direction, SUM AS sum, ACCOUNT AS account,
                        DT_CREATE AS dt_create, ID_USER_SIGNED AS user_signed, ID_COMMENT AS comment_id,
                        IS_PARTNER_PAYMENT AS is_partner,
                        ID_ADMIN_INWORKED AS admin_inworked, DT_ADMIN_INWORKED AS dt_admin_inworked,
                        ID_ADMIN_SIGNED AS admin_signed, DT_ADMIN_SIGNED AS dt_admin_signed,
                        ID_ACCEPT_USER_SIGNED AS accept_user, DT_ACCEPT_USER_SIGNED AS dt_accept,
                        ID_MOVEMENT_LINKED AS movement_linked
                 FROM base_payments
                 WHERE ID_USER = ? AND ACCRUAL_KEY = ?
                 ORDER BY ID DESC LIMIT 1'
            );
            $st->execute([$userId, $accrualKey]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_USER AS user_id, DT AS dt, DESCR AS descr,
                    DIRECTION AS direction, SUM AS sum, ACCOUNT AS account,
                    DT_CREATE AS dt_create, ID_USER_SIGNED AS user_signed, ID_COMMENT AS comment_id,
                    IS_PARTNER_PAYMENT AS is_partner,
                    ID_ADMIN_INWORKED AS admin_inworked, DT_ADMIN_INWORKED AS dt_admin_inworked,
                    ID_ADMIN_SIGNED AS admin_signed, DT_ADMIN_SIGNED AS dt_admin_signed,
                    ID_ACCEPT_USER_SIGNED AS accept_user, DT_ACCEPT_USER_SIGNED AS dt_accept,
                    ID_MOVEMENT_LINKED AS movement_linked
             FROM base_payments
             WHERE ID_USER = ? AND CAST(DIRECTION AS SIGNED) = 1 AND ACCOUNT = 0
               AND DESCR = ? AND DT >= ? AND DT <= ?
             ORDER BY ID DESC LIMIT 1'
        );
        $st->execute([$userId, $descr, $monthStart, $monthEnd]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }
}
