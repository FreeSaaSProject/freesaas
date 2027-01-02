<?php
declare(strict_types=1);

/**
 * Day availability: staff on shift × BookingSlots against occupancy.
 */
final class BookingAvailability
{
    /**
     * @param list<int> $productIds
     * @param int|null $excludeOrderId omit order from occupancy (edit re-check)
     * @param bool $allowPastLead when true, do not push rangeStart past "now+lead" (order edit)
     * @param int|null $leadSec override lead seconds (null → booking.lead_sec / 180)
     * @param int|list<int>|null $excludeProcedureId omit procedure(s) from occupancy (procedure / chain edit)
     * @param array{respect_staff_shift?:bool,interval_sec?:int} $opts
     *        respect_staff_shift default true — clip slots to PRICE_COL ∩ salon hours;
     *        interval_sec — slot step (5/10/15/20/30 min as seconds); default engine 5 min
     * @return array{
     *   date:string,
     *   timezone:string,
     *   day_start:int,
     *   day_end:int,
     *   products:list<array{id:int,name:string,time_sec:int,time_net:int,type_id:int}>,
     *   total_time:int,
     *   operators:list<array{
     *     id:int,
     *     name:string,
     *     slots:list<int>,
     *     slots_hhmm:list<string>,
     *     slots_detail:list<array{time:string,dt_start:int}>,
     *     available:bool
     *   }>
     * }
     */
    public static function forDay(
        string $dateYmd,
        array $productIds,
        ?int $onlyOperatorId = null,
        ?int $excludeOrderId = null,
        bool $allowPastLead = false,
        ?int $leadSec = null,
        $excludeProcedureId = null,
        array $opts = []
    ): array {
        $dayStart = self::parseDayStart($dateYmd);
        if ($dayStart === null) {
            throw new InvalidArgumentException(t('booking.err.date'));
        }
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds), static fn (int $id): bool => $id > 0)));
        if ($productIds === []) {
            throw new InvalidArgumentException(t('booking.err.products'));
        }

        $branchId = isset($opts['branch_id']) ? max(0, (int)$opts['branch_id']) : self::defaultBranchId();
        if ($branchId > 0 && class_exists('BranchCatalog', false)) {
            foreach ($productIds as $pid) {
                if (!BranchCatalog::isProductAllowed($pid, $branchId)) {
                    throw new InvalidArgumentException(t('branches.err.product_disabled'));
                }
            }
        }

        $products = self::loadProducts($productIds);
        if ($products === []) {
            throw new InvalidArgumentException(t('booking.err.products'));
        }

        $lead = $leadSec !== null ? max(0, min(7200, $leadSec)) : BookingSlots::defaultLeadSec();

        $dayEnd = (int)mktime(23, 59, 59, (int)date('n', $dayStart), (int)date('j', $dayStart), (int)date('Y', $dayStart));
        [$workHourStart, $workMinuteStart] = self::workDayStart($branchId);
        [$workHourEnd, $workMinuteEnd] = self::workDayEnd($branchId);
        $rangeStart = (int)mktime(
            $workHourStart,
            $workMinuteStart,
            0,
            (int)date('n', $dayStart),
            (int)date('j', $dayStart),
            (int)date('Y', $dayStart)
        );
        $todayStart = (int)mktime(0, 0, 0);
        // Past calendar days have no bookable slots (storefront / new booking).
        if (!$allowPastLead && $dayStart < $todayStart) {
            return [
                'date' => $dateYmd,
                'timezone' => self::timezoneName(),
                'day_start' => $dayStart,
                'day_end' => $dayEnd,
                'products' => $products,
                'total_time' => 0,
                'empty_reason' => 'past',
                'operators' => [],
            ];
        }
        if (!$allowPastLead && $dayStart === $todayStart) {
            $rangeStart = max($rangeStart, time() + $lead);
        }

        $respectStaffShift = !array_key_exists('respect_staff_shift', $opts) || !empty($opts['respect_staff_shift']);
        $intervalSec = isset($opts['interval_sec'])
            ? BookingSlots::normalizeIntervalSec((int)$opts['interval_sec'], BookingSlots::INTERVAL_SEC)
            : BookingSlots::INTERVAL_SEC;

        $used = BookingOccupancy::build($dayStart, $dayEnd + 1, $excludeOrderId, $excludeProcedureId);
        $shifts = class_exists(WorkweeksRepository::class, false)
            ? WorkweeksRepository::listForDay($dayStart, $branchId > 0 ? $branchId : null)
            : [];

        $shiftsOnDay = 0;
        $eligibleCount = 0;
        $operatorsOut = [];
        foreach ($shifts as $shift) {
            $opId = (int)($shift['id_operator'] ?? 0);
            if ($opId < 1) {
                continue;
            }
            $shiftsOnDay++;
            if ($onlyOperatorId !== null && $onlyOperatorId > 0 && $opId !== $onlyOperatorId) {
                continue;
            }
            // IS_HIDDEN staff stay bookable when on shift; assist_team still skipped.
            if (!empty($shift['assist_team'])) {
                continue;
            }
            if (!BookingOperatorGate::canPerform($opId, $products, $dayStart, false)) {
                continue;
            }
            $eligibleCount++;
            $opRangeStart = $rangeStart;
            $opWhEnd = $workHourEnd;
            $opWmEnd = $workMinuteEnd;
            if ($respectStaffShift && class_exists(WorkweeksRepository::class, false)) {
                $clipped = self::clipToStaffShift(
                    $dayStart,
                    (int)($shift['price_col'] ?? 1),
                    $opRangeStart,
                    $opWhEnd,
                    $opWmEnd
                );
                $opRangeStart = $clipped['range_start'];
                $opWhEnd = $clipped['hour_end'];
                $opWmEnd = $clipped['minute_end'];
            }
            $check = BookingSlots::check(
                $products,
                $opId,
                $used,
                $opRangeStart,
                $dayEnd,
                $opWhEnd,
                $opWmEnd,
                $intervalSec,
                [
                    'exclude_order_id' => $excludeOrderId,
                    'exclude_procedure_id' => $excludeProcedureId,
                    'exclude_event_id' => isset($opts['exclude_event_id']) ? (int)$opts['exclude_event_id'] : null,
                    'branch_id' => $branchId,
                ]
            );
            $slots = array_values($check['timeSlots']);
            sort($slots);
            $decorated = self::decorateSlots($slots);
            $opName = trim((string)($shift['operator_name'] ?? ''));
            if ($opName === '') {
                $opName = '#' . $opId;
            }
            $operatorsOut[] = [
                'id' => $opId,
                'name' => $opName,
                'slots' => $decorated['slots'],
                'slots_hhmm' => $decorated['slots_hhmm'],
                'slots_detail' => $decorated['slots_detail'],
                'available' => $check['result'],
                'total_time' => $check['totalTime'],
                'time_chill' => $check['timeChill'],
                'time_text' => $check['timeText'],
                'time_chill_text' => $check['timeChillText'],
            ];
        }

        if ($operatorsOut !== [] && class_exists('UsersRepository', false)) {
            $labels = [];
            foreach ($operatorsOut as $op) {
                $labels[(int)$op['id']] = (string)$op['name'];
            }
            $labels = UsersRepository::decorateStaffLabels($labels);
            foreach ($operatorsOut as $i => $op) {
                $oid = (int)$op['id'];
                if (isset($labels[$oid]) && $labels[$oid] !== '') {
                    $operatorsOut[$i]['name'] = $labels[$oid];
                }
            }
        }

        $totalTime = 0;
        if ($operatorsOut !== []) {
            $totalTime = (int)($operatorsOut[0]['total_time'] ?? 0);
        } else {
            $probe = BookingSlots::check(
                $products,
                1,
                [],
                $rangeStart,
                $dayEnd,
                $workHourEnd,
                $workMinuteEnd,
                $intervalSec
            );
            $totalTime = $probe['totalTime'];
        }

        $reason = '';
        if ($operatorsOut === []) {
            if ($shiftsOnDay < 1) {
                // Branch scope hides shifts with ID_BRANCH = 0: say so instead of a silent "no shifts".
                $reason = ($branchId > 0 && self::hasUnassignedShifts($dayStart)) ? 'branch_unassigned' : 'no_shifts';
            } elseif ($eligibleCount < 1) {
                $reason = 'none_can_do';
            } else {
                $reason = 'no_slots';
            }
        }

        return [
            'date' => date('Y-m-d', $dayStart),
            'timezone' => self::timezoneName(),
            'day_start' => $dayStart,
            'day_end' => $dayEnd,
            'products' => $products,
            'total_time' => $totalTime,
            'operators' => $operatorsOut,
            'shifts_on_day' => $shiftsOnDay,
            'eligible_on_day' => $eligibleCount,
            'empty_reason' => $reason,
        ];
    }

    /** PHP timezone id used for wall-clock slot labels (same for every slot of the day). */
    public static function timezoneName(): string
    {
        $tz = date_default_timezone_get();
        return $tz !== '' ? $tz : 'UTC';
    }

    /**
     * Pair unix starts with local HH:MM for agents (avoid zip of parallel arrays).
     *
     * @param list<int>|array<int,int> $slots
     * @return array{
     *   slots:list<int>,
     *   slots_hhmm:list<string>,
     *   slots_detail:list<array{time:string,dt_start:int}>
     * }
     */
    public static function decorateSlots(array $slots): array
    {
        $unix = [];
        $hhmm = [];
        $detail = [];
        foreach ($slots as $ts) {
            $ts = (int)$ts;
            if ($ts < 1) {
                continue;
            }
            $time = date('H:i', $ts);
            $unix[] = $ts;
            $hhmm[] = $time;
            $detail[] = ['time' => $time, 'dt_start' => $ts];
        }
        return [
            'slots' => $unix,
            'slots_hhmm' => $hhmm,
            'slots_detail' => $detail,
        ];
    }

    /**
     * Thin listing slots (15-min grid + first + after gap) and refresh hhmm/detail in place.
     *
     * @param array<string,mixed> $data forDay() payload
     */
    public static function applyListFilter(array &$data): void
    {
        foreach ($data['operators'] ?? [] as $i => $op) {
            if (!is_array($op)) {
                continue;
            }
            $decorated = self::decorateSlots(BookingSlots::filterListSlots(array_map('intval', $op['slots'] ?? [])));
            $data['operators'][$i]['slots'] = $decorated['slots'];
            $data['operators'][$i]['slots_hhmm'] = $decorated['slots_hhmm'];
            $data['operators'][$i]['slots_detail'] = $decorated['slots_detail'];
            $data['operators'][$i]['available'] = $decorated['slots'] !== [];
        }
        if (!isset($data['timezone']) || !is_string($data['timezone']) || $data['timezone'] === '') {
            $data['timezone'] = self::timezoneName();
        }
    }

    /** True when the day has shifts not attached to any branch (instance not yet migrated to branches). */
    private static function hasUnassignedShifts(int $dayStart): bool
    {
        if (!class_exists(WorkweeksRepository::class, false)) {
            return false;
        }
        foreach (WorkweeksRepository::listForDay($dayStart) as $shift) {
            if ((int)($shift['id_operator'] ?? 0) > 0 && (int)($shift['id_branch'] ?? 0) === 0) {
                return true;
            }
        }
        return false;
    }

    public static function parseDayStart(string $dateYmd): ?int
    {
        $dateYmd = trim($dateYmd);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateYmd)) {
            return null;
        }
        $parts = explode('-', $dateYmd);
        $ts = (int)mktime(0, 0, 0, (int)$parts[1], (int)$parts[2], (int)$parts[0]);
        return $ts > 0 ? $ts : null;
    }

    /**
     * @param list<int> $productIds
     * @return list<array{id:int,name:string,time_sec:int,time_net:int,type_id:int}>
     */
    public static function loadProducts(array $productIds): array
    {
        $out = [];
        foreach ($productIds as $id) {
            if (!class_exists(ProductsRepository::class, false)) {
                break;
            }
            $p = ProductsRepository::find($id);
            if ($p === null) {
                continue;
            }
            $timeSec = max(0, (int)($p['time_sec'] ?? 0));
            $timeNet = max(0, (int)($p['time_net'] ?? 0));
            $out[] = [
                'id' => $id,
                'name' => (string)($p['name'] ?? ''),
                'time_sec' => $timeSec,
                'time_net' => $timeNet,
                'type_id' => max(0, (int)($p['type_id'] ?? 0)),
            ];
        }
        return $out;
    }

    /**
     * Intersect salon search window with staff PRICE_COL lane.
     *
     * @return array{range_start:int,hour_end:int,minute_end:int}
     */
    public static function clipToStaffShift(
        int $dayStart,
        int $priceCol,
        int $rangeStart,
        int $workHourEnd,
        int $workMinuteEnd
    ): array {
        $out = [
            'range_start' => $rangeStart,
            'hour_end' => $workHourEnd,
            'minute_end' => $workMinuteEnd,
        ];
        if ($dayStart <= 0 || $priceCol < 1 || !class_exists(WorkweeksRepository::class, false)) {
            return $out;
        }
        $range = WorkweeksRepository::shiftRangeForDay($dayStart, $priceCol);
        if ($range === null) {
            return $out;
        }
        $out['range_start'] = max($rangeStart, (int)$range['start']);
        $salonEnd = (int)mktime(
            $workHourEnd,
            $workMinuteEnd,
            59,
            (int)date('n', $dayStart),
            (int)date('j', $dayStart),
            (int)date('Y', $dayStart)
        );
        $staffEnd = (int)$range['end'];
        $clipEnd = min($salonEnd, $staffEnd);
        $out['hour_end'] = (int)date('G', $clipEnd);
        $out['minute_end'] = (int)date('i', $clipEnd);
        return $out;
    }

    private static function defaultBranchId(): int
    {
        if (!class_exists('BranchContext', false)) {
            return 0;
        }
        if (AppRuntime::isStorefront()) {
            return BranchContext::storefrontBranchId();
        }
        if (BranchContext::isActive()) {
            return BranchContext::currentBranchId();
        }
        return 0;
    }

    /**
     * Salon window from base_branches (if branch override set) or cfg/modules/calendar.ini [calendar].
     *
     * @return array{0:int,1:int} hour, minute
     */
    public static function workDayStart(int $branchId = 0): array
    {
        if ($branchId > 0 && class_exists('BranchesRepository', false)) {
            $bh = BranchesRepository::workHours($branchId);
            if ($bh !== null) {
                return [(int)$bh['hour_start'], (int)$bh['minute_start']];
            }
        }
        return [
            max(0, min(23, (int)Config::get('calendar', 'hour_start', 10))),
            max(0, min(59, (int)Config::get('calendar', 'minute_start', 0))),
        ];
    }

    /** @return array{0:int,1:int} hour, minute */
    public static function workDayEnd(int $branchId = 0): array
    {
        if ($branchId > 0 && class_exists('BranchesRepository', false)) {
            $bh = BranchesRepository::workHours($branchId);
            if ($bh !== null) {
                return [(int)$bh['hour_end'], (int)$bh['minute_end']];
            }
        }
        return [
            max(0, min(23, (int)Config::get('calendar', 'hour_end', 22))),
            max(0, min(59, (int)Config::get('calendar', 'minute_end', 0))),
        ];
    }
}
