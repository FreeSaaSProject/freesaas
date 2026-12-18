<?php
declare(strict_types=1);

/**
 * Thin storefront bridge to the booking slot engine.
 * Slot math stays in booking; this only detects when cart needs a wizard
 * and shapes public master cards (first name + photo, no full FIO).
 */
final class SitesBooking
{
    /** Default sliding window (days inclusive from today). */
    private const DEFAULT_LOOKAHEAD_DAYS = 14;

    public static function active(): bool
    {
        if (!class_exists(ModuleManager::class, false)) {
            return false;
        }
        $on = ModuleManager::isEnabled('booking')
            || (ModuleManager::isConfigEnabled('booking')
                && class_exists(BookingAvailability::class, false));
        if (!$on) {
            return false;
        }
        return class_exists(BookingAvailability::class, false)
            && class_exists(BookingBook::class, false)
            && class_exists(BookingCatalog::class, false);
    }

    /**
     * True when booking is on and every cart line is a bookable service.
     * Mixed goods carts keep the simple checkout (no slot).
     */
    public static function needsBooking(): bool
    {
        if (!self::active()) {
            return false;
        }
        $ids = self::productIds();
        if ($ids === []) {
            return false;
        }
        $bookable = [];
        foreach (BookingCatalog::listServices() as $p) {
            $pid = (int)($p['id'] ?? 0);
            if ($pid > 0) {
                $bookable[$pid] = true;
            }
        }
        foreach ($ids as $id) {
            if (!isset($bookable[$id])) {
                return false;
            }
        }
        return true;
    }

    /** Unique product ids in cart (for availability query). */
    public static function productIds(): array
    {
        $ids = [];
        foreach (SitesCart::lines() as $line) {
            $id = (int)($line['id'] ?? 0);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        return array_map('intval', array_keys($ids));
    }

    /**
     * Flattened product ids (qty expanded) for slot duration / book.
     *
     * @return list<int>
     */
    public static function productIdsFlat(): array
    {
        $ids = [];
        foreach (SitesCart::orderLines() as $line) {
            $id = (int)($line['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Public first name only (legacy eventCreator2: second word of FIO).
     */
    public static function publicDisplayName(string $fullName, int $operatorId = 0): string
    {
        $fullName = trim(preg_replace('/\s+/u', ' ', $fullName) ?? '');
        if ($fullName !== '') {
            $parts = preg_split('/\s+/u', $fullName) ?: [];
            if (count($parts) >= 2) {
                return (string)$parts[1];
            }
            if (isset($parts[0]) && $parts[0] !== '') {
                return (string)$parts[0];
            }
        }
        return $operatorId > 0
            ? t('sites.cart.master_n', ['n' => $operatorId])
            : t('sites.cart.master_fallback');
    }

    /**
     * @return array{id:int,display_name:string,photo:string,initial:string}
     */
    public static function operatorPublicCard(int $operatorId, string $fallbackName = ''): array
    {
        $name = $fallbackName;
        $photo = '';
        $row = self::loadPublicStaff($operatorId);
        if ($row !== null) {
            if (trim((string)($row['name'] ?? '')) !== '') {
                $name = (string)$row['name'];
            }
            $photo = trim((string)($row['photo'] ?? ''));
        }
        $display = self::publicDisplayName($name, $operatorId);
        $initial = mb_strtoupper(mb_substr($display, 0, 1));
        return [
            'id' => $operatorId,
            'display_name' => $display,
            'photo' => $photo,
            'initial' => $initial !== '' ? $initial : '•',
        ];
    }

    /**
     * Masters with at least one free slot in the configured horizon (master-first mode).
     *
     * @param list<int> $productIds
     * @return list<array{id:int,display_name:string,photo:string,initial:string,first_date:string,slots_hint:int}>
     */
    public static function listMastersAhead(array $productIds, ?int $days = null): array
    {
        $seen = [];
        foreach (self::candidateDates($days) as $ymd) {
            try {
                $av = BookingAvailability::forDay(
                    $ymd,
                    $productIds,
                    null,
                    null,
                    false,
                    self::leadSec(),
                    null,
                    self::bookingSlotOpts()
                );
            } catch (Throwable $e) {
                continue;
            }
            foreach ($av['operators'] ?? [] as $op) {
                if (empty($op['available']) || empty($op['slots'])) {
                    continue;
                }
                $id = (int)($op['id'] ?? 0);
                if ($id < 1 || isset($seen[$id])) {
                    continue;
                }
                $card = self::operatorPublicCard($id, (string)($op['name'] ?? ''));
                $thinned = self::filterClientSlots(array_map('intval', $op['slots'] ?? []));
                $seen[$id] = $card + [
                    'first_date' => $ymd,
                    'slots_hint' => count($thinned),
                ];
            }
        }
        $out = array_values($seen);
        usort($out, static function (array $a, array $b): int {
            return strcmp((string)$a['display_name'], (string)$b['display_name']);
        });
        return $out;
    }

    /**
     * Dates with slots for one master (master-first step 2).
     * Pass $operatorId = 0 for any master (union).
     *
     * @param list<int> $productIds
     * @return list<array{date:string,slots:int}>
     */
    public static function listDatesForOperator(array $productIds, int $operatorId = 0, ?int $days = null): array
    {
        $out = [];
        foreach (self::candidateDates($days) as $ymd) {
            try {
                $av = BookingAvailability::forDay(
                    $ymd,
                    $productIds,
                    $operatorId > 0 ? $operatorId : null,
                    null,
                    false,
                    self::leadSec(),
                    null,
                    self::bookingSlotOpts()
                );
            } catch (Throwable $e) {
                continue;
            }
            $slots = 0;
            foreach ($av['operators'] ?? [] as $op) {
                if (empty($op['available']) || empty($op['slots'])) {
                    continue;
                }
                if ($operatorId > 0 && (int)($op['id'] ?? 0) !== $operatorId) {
                    continue;
                }
                $slots += count(self::filterClientSlots(array_map('intval', $op['slots'] ?? [])));
            }
            if ($slots > 0) {
                $out[] = ['date' => $ymd, 'slots' => $slots];
            }
        }
        return $out;
    }

    /** Storefront lead seconds (own ini; default 10 min — not likespa/terminals). */
    public static function leadSec(): int
    {
        $raw = Config::get('sites', 'booking_lead_sec', 600);
        $n = is_numeric($raw) ? (int)$raw : 600;
        return max(0, min(7200, $n));
    }

    /** Sliding horizon in days (inclusive from today). Default 14, max 365. */
    public static function lookaheadDays(): int
    {
        $raw = Config::get('sites', 'booking_lookahead_days', self::DEFAULT_LOOKAHEAD_DAYS);
        $n = is_numeric($raw) ? (int)$raw : self::DEFAULT_LOOKAHEAD_DAYS;
        return max(1, min(365, $n));
    }

    /**
     * Hard cutoff Y-m-d (inclusive). Empty = no absolute end date.
     * Booking is unavailable for dates after this day.
     */
    public static function untilDate(): string
    {
        $raw = trim((string)Config::get('sites', 'booking_until_date', ''));
        if ($raw !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return $raw;
        }
        return '';
    }

    /**
     * Explicitly blocked calendar days (Y-m-d), sorted unique.
     *
     * @return list<string>
     */
    public static function blockedDates(): array
    {
        $raw = (string)Config::get('sites', 'booking_blocked_dates', '');
        return self::parseBlockedDates($raw);
    }

    /**
     * @return list<string>
     */
    public static function parseBlockedDates(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', $raw) ?: [] as $part) {
            $part = trim((string)$part);
            if ($part !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $part)) {
                $out[$part] = $part;
            }
        }
        $list = array_values($out);
        sort($list, SORT_STRING);
        return $list;
    }

    /**
     * Why a date is not bookable on the storefront, or '' if ok.
     * Reasons: past | horizon | until | blocked | invalid
     */
    public static function dateBlockReason(string $ymd): string
    {
        $ymd = trim($ymd);
        if ($ymd === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd)) {
            return 'invalid';
        }
        $today = date('Y-m-d');
        if ($ymd < $today) {
            return 'past';
        }
        $until = self::untilDate();
        if ($until !== '' && $ymd > $until) {
            return 'until';
        }
        $lastSliding = date('Y-m-d', (int)mktime(0, 0, 0) + (self::lookaheadDays() - 1) * 86400);
        if ($ymd > $lastSliding) {
            return 'horizon';
        }
        if (in_array($ymd, self::blockedDates(), true)) {
            return 'blocked';
        }
        return '';
    }

    public static function isDateBookable(string $ymd): bool
    {
        return self::dateBlockReason($ymd) === '';
    }

    /**
     * Y-m-d days inside sliding window ∩ until, minus blocked.
     *
     * @return list<string>
     */
    public static function candidateDates(?int $daysOverride = null): array
    {
        $days = $daysOverride !== null
            ? max(1, min(365, $daysOverride))
            : self::lookaheadDays();
        $until = self::untilDate();
        $blocked = array_fill_keys(self::blockedDates(), true);
        $out = [];
        $today = (int)mktime(0, 0, 0);
        for ($i = 0; $i < $days; $i++) {
            $ymd = date('Y-m-d', $today + ($i * 86400));
            if ($until !== '' && $ymd > $until) {
                break;
            }
            if (isset($blocked[$ymd])) {
                continue;
            }
            $out[] = $ymd;
        }
        return $out;
    }

    /**
     * Persist storefront slot + horizon settings (calendar settings embed).
     *
     * @param array<string,mixed> $post
     */
    public static function saveSlotIntervalFromPost(array $post): void
    {
        $raw = $post['booking_slot_interval_min'] ?? 15;
        $n = class_exists(BookingSlots::class, false)
            ? BookingSlots::normalizeIntervalMinutes($raw, 15)
            : (in_array((int)$raw, [5, 10, 15, 20, 30], true) ? (int)$raw : 15);
        Config::set('sites', 'booking_slot_interval_min', (string)$n);

        $look = max(1, min(365, (int)($post['booking_lookahead_days'] ?? self::DEFAULT_LOOKAHEAD_DAYS)));
        Config::set('sites', 'booking_lookahead_days', (string)$look);

        $until = trim((string)($post['booking_until_date'] ?? ''));
        if ($until !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) {
            Config::set('sites', 'booking_until_date', $until);
        } else {
            Config::set('sites', 'booking_until_date', '');
        }

        $blocked = self::parseBlockedDates((string)($post['booking_blocked_dates'] ?? ''));
        Config::set('sites', 'booking_blocked_dates', $blocked !== [] ? implode("\n", $blocked) : '');
    }

    /** Storefront slot grid (minutes). Default 15. */
    public static function slotIntervalMin(): int
    {
        $raw = Config::get('sites', 'booking_slot_interval_min', 15);
        return class_exists(BookingSlots::class, false)
            ? BookingSlots::normalizeIntervalMinutes($raw, 15)
            : (in_array((int)$raw, [5, 10, 15, 20, 30], true) ? (int)$raw : 15);
    }

    public static function slotIntervalSec(): int
    {
        return self::slotIntervalMin() * 60;
    }

    /** @return array{interval_sec:int,branch_id?:int} */
    public static function bookingSlotOpts(): array
    {
        $opts = ['interval_sec' => self::slotIntervalSec()];
        if (class_exists('BranchContext', false)) {
            $bid = BranchContext::storefrontBranchId();
            if ($bid > 0) {
                $opts['branch_id'] = $bid;
            }
        }
        return $opts;
    }

    /**
     * Client-facing slots: first free + channel grid + first after a gap.
     *
     * @param list<int> $slots unix timestamps
     * @return list<int>
     */
    public static function filterClientSlots(array $slots): array
    {
        if (class_exists(BookingSlots::class, false)) {
            return BookingSlots::filterListSlots($slots, self::slotIntervalSec());
        }
        $slots = array_values(array_unique(array_filter(
            array_map('intval', $slots),
            static fn (int $t): bool => $t > 0
        )));
        sort($slots, SORT_NUMERIC);
        return $slots;
    }

    /**
     * Shape day availability for the public cart JSON (no full FIO).
     * Slots follow booking_slot_interval_min; assertSlot uses the same channel grid.
     *
     * @param array<string,mixed> $data BookingAvailability::forDay result
     * @return list<array{id:int,display_name:string,photo:string,initial:string,slots:list<int>,slots_hhmm:list<string>,slots_detail:list<array{time:string,dt_start:int}>}>
     */
    public static function publicOperatorsFromDay(array $data): array
    {
        $ops = [];
        foreach ($data['operators'] ?? [] as $op) {
            if (empty($op['available']) || empty($op['slots'])) {
                continue;
            }
            $id = (int)($op['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $card = self::operatorPublicCard($id, (string)($op['name'] ?? ''));
            $rawSlots = array_values(array_map('intval', $op['slots'] ?? []));
            $decorated = BookingAvailability::decorateSlots(self::filterClientSlots($rawSlots));
            $ops[] = $card + [
                'slots' => $decorated['slots'],
                'slots_hhmm' => $decorated['slots_hhmm'],
                'slots_detail' => $decorated['slots_detail'],
            ];
        }
        return $ops;
    }

    /**
     * Pick any operator who has a free slot at $dtStart (for «any master»).
     *
     * @param list<int> $productIds
     */
    public static function resolveOperatorForSlot(string $ymd, array $productIds, int $dtStart): int
    {
        if ($dtStart < 1 || !self::isDateBookable($ymd)) {
            return 0;
        }
        try {
            $data = BookingAvailability::forDay(
                $ymd,
                $productIds,
                null,
                null,
                false,
                self::leadSec(),
                null,
                self::bookingSlotOpts()
            );
        } catch (Throwable $e) {
            return 0;
        }
        foreach ($data['operators'] ?? [] as $op) {
            if (empty($op['available']) || empty($op['slots'])) {
                continue;
            }
            $id = (int)($op['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            foreach ($op['slots'] as $ts) {
                if ((int)$ts === $dtStart) {
                    return $id;
                }
            }
        }
        return 0;
    }

    /**
     * Overlay meta for cart UI (FREE_TICKET threshold, hints).
     *
     * @return array{
     *   free_ticket_threshold:int,
     *   free_ticket_eligible:bool,
     *   free_ticket_hint:string,
     *   free_ticket_not_today:string
     * }
     */
    public static function cartMeta(): array
    {
        $total = SitesCart::total();
        $payload = EventBus::emit('sites.cart.booking', [
            'total' => $total,
            'product_ids' => self::productIds(),
            'free_ticket_threshold' => 0,
            'free_ticket_eligible' => false,
            'free_ticket_hint' => '',
            'free_ticket_not_today' => '',
        ]);
        return [
            'free_ticket_threshold' => max(0, (int)($payload['free_ticket_threshold'] ?? 0)),
            'free_ticket_eligible' => !empty($payload['free_ticket_eligible']),
            'free_ticket_hint' => (string)($payload['free_ticket_hint'] ?? ''),
            'free_ticket_not_today' => (string)($payload['free_ticket_not_today'] ?? ''),
            'host_branch_id' => (int)($payload['host_branch_id'] ?? 0),
            'selected_branch_id' => (int)($payload['selected_branch_id'] ?? 0),
            'needs_branch_select' => !empty($payload['needs_branch_select']),
            'branches' => is_array($payload['branches'] ?? null) ? $payload['branches'] : [],
        ];
    }

    /** @return array{name?:string,photo?:string}|null */
    private static function loadPublicStaff(int $operatorId): ?array
    {
        if ($operatorId < 1 || !Database::tableExists('base_users')) {
            return null;
        }
        $cols = ['id', 'name'];
        if (Database::columnExists('base_users', 'photo')) {
            $cols[] = 'photo';
        }
        $sqlCols = implode(', ', array_map(static fn (string $c): string => '`' . $c . '`', $cols));
        $st = Database::pdo()->prepare("SELECT $sqlCols FROM base_users WHERE id = ? LIMIT 1");
        $st->execute([$operatorId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}
