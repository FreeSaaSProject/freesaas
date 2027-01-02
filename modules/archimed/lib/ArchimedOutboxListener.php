<?php
declare(strict_types=1);

/** Enqueue FreeSaaS changes for ArchiMed+ push; skip echo when sync_origin=archimed. */
final class ArchimedOutboxListener
{
    /** @param array<string,mixed> $payload */
    public static function onClientsChanged(array $payload): array
    {
        if (!ArchimedConfig::pushEnabled() || self::isEcho($payload)) {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if ($id < 1 || !class_exists('ClientsRepository', false)) {
            return $payload;
        }
        $row = ClientsRepository::find($id);
        if ($row === null) {
            return $payload;
        }
        ArchimedOutboxRepository::enqueue('client', $id, 'upsert', [
            'fields' => [
                'phone' => (string)($row['tel'] ?? ''),
                'name' => (string)($row['name'] ?? ''),
                'surname' => (string)($row['surname'] ?? ''),
                'pname' => (string)($row['pname'] ?? ''),
                'patronymic' => (string)($row['patronymic'] ?? ''),
                'mail' => (string)($row['mail'] ?? ''),
                'birthday' => (string)($row['birthday'] ?? ''),
            ],
        ]);
        return $payload;
    }

    /** @param array<string,mixed> $payload */
    public static function onCalendarEventSaved(array $payload): array
    {
        if (!ArchimedConfig::pushEnabled() || !ArchimedConfig::appointmentSotIsFreesaas() || self::isEcho($payload)) {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if ($id < 1 || !class_exists('EventsRepository', false)) {
            return $payload;
        }
        $row = EventsRepository::find($id);
        if ($row === null || !empty($row['is_block'])) {
            return $payload;
        }
        ArchimedOutboxRepository::enqueue('appointment', $id, !empty($payload['is_new']) ? 'create' : 'upsert', [
            'dtstart' => (int)($row['dtstart'] ?? 0),
            'dtend' => (int)($row['dtend'] ?? 0),
            'id_operator' => (int)($row['id_operator'] ?? 0),
            'id_user' => (int)($row['id_user'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'descr' => (string)($row['descr'] ?? ''),
            'id_branch' => (int)($row['id_branch'] ?? 0),
        ]);
        return $payload;
    }

    /** @param array<string,mixed> $payload */
    public static function onCalendarEventDeleted(array $payload): array
    {
        if (!ArchimedConfig::pushEnabled() || !ArchimedConfig::appointmentSotIsFreesaas() || self::isEcho($payload)) {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if ($id < 1) {
            return $payload;
        }
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
        ArchimedOutboxRepository::enqueue('appointment', $id, 'delete', [
            'id_branch' => (int)($row['id_branch'] ?? 0),
        ]);
        return $payload;
    }

    /**
     * Storefront / bot / staff booking writes into the MIS while ArchiMed is SoT.
     *
     * @param array<string,mixed> $payload
     */
    public static function onBookingAfter(array $payload): array
    {
        if (!ArchimedConfig::pushEnabled() || ArchimedConfig::appointmentSotIsFreesaas()) {
            return $payload;
        }
        $orderId = (int)($payload['order_id'] ?? 0);
        if ($orderId < 1) {
            return $payload;
        }
        $p = is_array($payload['payload'] ?? null) ? $payload['payload'] : [];
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
        ArchimedOutboxRepository::enqueue('booking', $orderId, 'create', [
            'dtstart' => (int)($p['dt_event'] ?? $row['dt_event'] ?? 0),
            'id_operator' => (int)($p['id_cosmetolog'] ?? $row['id_cosmetolog'] ?? 0),
            'id_user' => (int)($p['id_user'] ?? $row['id_user'] ?? 0),
            'name' => '',
            'phone' => (string)($p['phone'] ?? $row['phone'] ?? ''),
            'id_branch' => (int)($p['id_branch'] ?? $row['id_branch'] ?? 0),
        ]);
        return $payload;
    }

    /** @param array<string,mixed> $payload */
    private static function isEcho(array $payload): bool
    {
        if (ArchimedSyncContext::isExternal()) {
            return true;
        }
        return (string)($payload['sync_origin'] ?? '') === 'archimed';
    }
}
