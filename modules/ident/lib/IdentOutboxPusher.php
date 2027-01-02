<?php
declare(strict_types=1);

/**
 * IDENT does not accept outbound REST. Flush marks tickets ready for GetTickets.
 * IDENT then pulls them on its own schedule.
 */
final class IdentOutboxPusher
{
    /**
     * @return array{ok:bool,processed:int,errors:int,message?:string}
     */
    public static function flush(int $limit = 20): array
    {
        if (!IdentConfig::pushEnabled()) {
            return ['ok' => true, 'processed' => 0, 'errors' => 0, 'message' => 'push disabled'];
        }
        if (!IdentConfig::apiReady()) {
            return ['ok' => false, 'processed' => 0, 'errors' => 0, 'message' => 'api config incomplete'];
        }
        $processed = 0;
        $errors = 0;
        foreach (IdentOutboxRepository::claimPending($limit) as $row) {
            $id = (int)$row['id'];
            $entity = (string)$row['entity'];
            $op = (string)$row['op'];
            $payload = json_decode((string)($row['payload_json'] ?? ''), true);
            if (!is_array($payload)) {
                $payload = [];
            }
            try {
                self::readyOne($entity, $op, $payload);
                IdentOutboxRepository::markDone($id);
                $processed++;
            } catch (Throwable $e) {
                IdentOutboxRepository::markError($id, $e->getMessage());
                $errors++;
            }
        }
        IdentSyncStateRepository::mark('outbox_flush', $errors === 0, '', [
            'processed' => $processed,
            'errors' => $errors,
        ]);
        return ['ok' => $errors === 0, 'processed' => $processed, 'errors' => $errors];
    }

    /** @param array<string,mixed> $payload */
    private static function readyOne(string $entity, string $op, array $payload): void
    {
        if ($entity === 'client') {
            return;
        }
        if ($entity !== 'appointment' && $entity !== 'booking') {
            throw new RuntimeException('unknown outbox entity');
        }
        if ($op === 'delete') {
            return;
        }
        $phone = trim((string)($payload['phone'] ?? ''));
        $clientId = (int)($payload['id_user'] ?? 0);
        if ($phone === '' && $clientId > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($clientId);
            $phone = is_array($c) ? trim((string)($c['tel'] ?? '')) : '';
        }
        if ($phone === '') {
            throw new RuntimeException('phone required for IDENT ticket');
        }
    }
}
