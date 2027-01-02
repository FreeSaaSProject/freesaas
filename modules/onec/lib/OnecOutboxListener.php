<?php
declare(strict_types=1);

/** Enqueue FreeSaaS changes for 1C push; skip echo when sync_origin=onec. */
final class OnecOutboxListener
{
    /** @param array<string,mixed> $payload */
    public static function onClientsChanged(array $payload): array
    {
        if (self::isEcho($payload)) {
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
        $fields = [
            'phone' => (string)($row['tel'] ?? ''),
            'name' => (string)($row['name'] ?? ''),
            'surname' => (string)($row['surname'] ?? ''),
            'pname' => (string)($row['pname'] ?? ''),
            'patronymic' => (string)($row['patronymic'] ?? ''),
            'mail' => (string)($row['mail'] ?? ''),
            'birthday' => (string)($row['birthday'] ?? ''),
            'gender' => $row['gender'] ?? null,
        ];
        foreach (self::pushConnections() as $conn) {
            OnecOutboxRepository::enqueue((int)$conn['id'], 'client', $id, 'upsert', ['fields' => $fields]);
        }

        return $payload;
    }

    /** @param array<string,mixed> $payload */
    public static function onCalendarEventSaved(array $payload): array
    {
        if (self::isEcho($payload)) {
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
        $body = [
            'dtstart' => (int)($row['dtstart'] ?? 0),
            'dtend' => (int)($row['dtend'] ?? 0),
            'id_operator' => (int)($row['id_operator'] ?? 0),
            'id_user' => (int)($row['id_user'] ?? 0),
            'name' => (string)($row['name'] ?? ''),
            'phone' => (string)($row['phone'] ?? ''),
            'descr' => (string)($row['descr'] ?? ''),
        ];
        foreach (self::pushConnections() as $conn) {
            if ((string)($conn['appointment_sot'] ?? 'onec') !== 'freesaas') {
                continue;
            }
            OnecOutboxRepository::enqueue((int)$conn['id'], 'appointment', $id, !empty($payload['is_new']) ? 'create' : 'upsert', $body);
        }

        return $payload;
    }

    /** @param array<string,mixed> $payload */
    public static function onCalendarEventDeleted(array $payload): array
    {
        if (self::isEcho($payload)) {
            return $payload;
        }
        $id = (int)($payload['id'] ?? 0);
        if ($id < 1) {
            return $payload;
        }
        foreach (self::pushConnections() as $conn) {
            if ((string)($conn['appointment_sot'] ?? 'onec') !== 'freesaas') {
                continue;
            }
            OnecOutboxRepository::enqueue((int)$conn['id'], 'appointment', $id, 'delete', []);
        }

        return $payload;
    }

    /**
     * Storefront / bot / staff booking writes into 1C while 1C is the appointment SoT.
     *
     * @param array<string,mixed> $payload
     */
    public static function onBookingAfter(array $payload): array
    {
        $orderId = (int)($payload['order_id'] ?? 0);
        if ($orderId < 1) {
            return $payload;
        }
        $p = is_array($payload['payload'] ?? null) ? $payload['payload'] : [];
        $row = is_array($payload['row'] ?? null) ? $payload['row'] : [];
        $body = [
            'dtstart' => (int)($p['dt_event'] ?? $row['dt_event'] ?? 0),
            'id_operator' => (int)($p['id_cosmetolog'] ?? $row['id_cosmetolog'] ?? 0),
            'id_user' => (int)($p['id_user'] ?? $row['id_user'] ?? 0),
            'id_good' => (int)($p['id_good'] ?? $row['id_good'] ?? 0),
            'name' => '',
            'phone' => (string)($p['phone'] ?? $row['phone'] ?? ''),
        ];
        foreach (self::pushConnections() as $conn) {
            if ((string)($conn['appointment_sot'] ?? 'onec') === 'freesaas') {
                continue;
            }
            OnecOutboxRepository::enqueue((int)$conn['id'], 'booking', $orderId, 'create', $body);
        }

        return $payload;
    }

    /** @return list<array<string,mixed>> */
    private static function pushConnections(): array
    {
        if (!OnecOutboxRepository::tableReady() || !OnecConnectionsRepository::tableReady()) {
            return [];
        }
        if (class_exists('ImportDataMode', false) && ImportDataMode::isPseudonymized()) {
            return [];
        }
        $out = [];
        foreach (OnecConnectionsRepository::all() as $conn) {
            if (empty($conn['enabled']) || empty($conn['push_enabled']) || (string)$conn['config_id'] === '') {
                continue;
            }
            $cfg = OnecConfigurations::get((string)$conn['config_id']);
            if ($cfg instanceof OnecWritable) {
                $out[] = $conn;
            }
        }

        return $out;
    }

    /** @param array<string,mixed> $payload */
    private static function isEcho(array $payload): bool
    {
        if (OnecSyncContext::isExternal()) {
            return true;
        }

        return (string)($payload['sync_origin'] ?? '') === 'onec';
    }
}
