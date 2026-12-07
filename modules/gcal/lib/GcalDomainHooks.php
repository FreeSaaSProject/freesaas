<?php
declare(strict_types=1);

/** Soft bridges: occupancy collect + calendar/booking/orders enqueue + workweek availability. */
final class GcalDomainHooks
{
    public static function register(): void
    {
        EventBus::on('booking.occupancy.collect', [self::class, 'onOccupancy']);
        EventBus::on('calendar.event.saved', [self::class, 'onEventSaved']);
        EventBus::on('calendar.event.deleted', [self::class, 'onEventDeleted']);
        EventBus::on('booking.book.after', [self::class, 'onBookAfter']);
        EventBus::on('orders.created', [self::class, 'onOrderCreated']);
        EventBus::on('orders.cancelled', [self::class, 'onOrderCancelled']);
        EventBus::on('core.news_item.meta', [self::class, 'onNewsMetaMirror']);
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onOccupancy($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        if (!GcalConfig::enabled()) {
            return $payload;
        }
        $used = is_array($payload['used'] ?? null) ? $payload['used'] : [];
        $dayStart = (int)($payload['day_start'] ?? 0);
        $dayEnd = (int)($payload['day_end'] ?? 0);
        foreach (GcalSyncRepository::busyIntervalsForRange($dayStart, $dayEnd) as $iv) {
            $op = (int)$iv['op'];
            if ($op < 1) {
                continue;
            }
            $used[$op][$iv['key']] = [
                'DTSTART' => (int)$iv['start'],
                'DTEND' => (int)$iv['end'],
                'ID_GOOD' => 0,
                'ID_BRANCH' => 0,
            ];
        }
        $payload['used'] = $used;
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onEventSaved($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        if (!GcalConfig::enabled() || !GcalConfig::syncEvents()) {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if ($id > 0) {
            GcalSyncService::maybeEnqueueKind('event', $id, !empty($payload['is_new']) ? 'create' : 'update');
        }
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onEventDeleted($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        if (!GcalConfig::enabled() || !GcalConfig::syncEvents()) {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if ($id > 0) {
            GcalSyncRepository::enqueueKind('event', $id, 'delete', 0, true);
        }
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onBookAfter($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        if (!GcalConfig::enabled() || !GcalConfig::syncOrders()) {
            return $payload;
        }
        $orderId = (int)($payload['order_id'] ?? $payload['id'] ?? 0);
        if ($orderId > 0) {
            GcalSyncService::maybeEnqueueKind('order', $orderId, 'create');
        }
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onOrderCreated($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        if (!GcalConfig::enabled() || !GcalConfig::syncOrders()) {
            return $payload;
        }
        $orderId = (int)($payload['id'] ?? $payload['order_id'] ?? 0);
        if ($orderId > 0) {
            GcalSyncService::maybeEnqueueKind('order', $orderId, 'create');
        }
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onOrderCancelled($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        if (!GcalConfig::enabled() || !GcalConfig::syncOrders()) {
            return $payload;
        }
        $orderId = (int)($payload['id'] ?? $payload['order_id'] ?? 0);
        if ($orderId > 0) {
            GcalSyncRepository::enqueueKind('order', $orderId, 'delete', 0, true);
        }
        return $payload;
    }

    /**
     * @param mixed $payload
     * @return array<string,mixed>
     */
    public static function onNewsMetaMirror($payload): array
    {
        $payload = is_array($payload) ? $payload : [];
        $row = $payload['row'] ?? null;
        if (!is_array($row) || (int)($row['TYPE'] ?? 0) !== 2) {
            return $payload;
        }
        $nid = (int)($row['ID'] ?? 0);
        if ($nid > 0 && GcalSyncService::isMirrorNews($nid)) {
            $html = (string)($payload['html'] ?? '');
            $html .= ' <span class="chip chip-gcal-mirror" title="' . te('gcal.mirror.readonly') . '">'
                . te('gcal.mirror.readonly') . '</span>';
            $payload['html'] = $html;
        }
        return $payload;
    }
}
