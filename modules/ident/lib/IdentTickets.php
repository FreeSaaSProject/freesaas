<?php
declare(strict_types=1);

/** Tickets IDENT pulls via GetTickets. Official HTTP cannot push a card another way. */
final class IdentTickets
{
    /**
     * @return list<array<string,mixed>>
     */
    public static function list(int $from, int $to, int $limit, int $offset): array
    {
        if (!IdentConfig::pushEnabled()) {
            return [];
        }
        $rows = [];
        foreach (self::sourceRows() as $row) {
            $created = (int)($row['created'] ?? 0);
            if ($from > 0 && $created < $from) {
                continue;
            }
            if ($to > 0 && $created > $to) {
                continue;
            }
            $ticket = self::toTicket($row);
            if ($ticket !== null) {
                $rows[] = $ticket;
            }
        }
        usort($rows, static function (array $a, array $b): int {
            return strcmp((string)$a['DateAndTime'], (string)$b['DateAndTime']);
        });
        if ($offset > 0) {
            $rows = array_slice($rows, $offset);
        }
        if ($limit > 0) {
            $rows = array_slice($rows, 0, $limit);
        }
        return array_values($rows);
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function sourceRows(): array
    {
        $out = [];
        if (!IdentOutboxRepository::tableReady()) {
            return $out;
        }
        $st = Database::pdo()->query(
            "SELECT id, entity, local_id, op, payload_json, created_at
             FROM base_ident_outbox
             WHERE entity IN ('appointment','booking') AND op <> 'delete' AND status IN ('pending','done')
             ORDER BY id ASC"
        );
        foreach ($st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $row) {
            $payload = json_decode((string)($row['payload_json'] ?? ''), true);
            if (!is_array($payload)) {
                $payload = [];
            }
            $out[] = [
                'id' => 'fs-' . (string)$row['entity'] . '-' . (int)$row['local_id'],
                'created' => (int)($row['created_at'] ?? 0),
                'dtstart' => (int)($payload['dtstart'] ?? 0),
                'dtend' => (int)($payload['dtend'] ?? 0),
                'id_operator' => (int)($payload['id_operator'] ?? 0),
                'id_user' => (int)($payload['id_user'] ?? 0),
                'name' => (string)($payload['name'] ?? ''),
                'phone' => (string)($payload['phone'] ?? ''),
                'descr' => (string)($payload['descr'] ?? ''),
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private static function toTicket(array $row): ?array
    {
        $phone = trim((string)($row['phone'] ?? ''));
        $name = trim((string)($row['name'] ?? ''));
        $clientId = (int)($row['id_user'] ?? 0);
        $mail = '';
        if ($clientId > 0 && class_exists('ClientsRepository', false)) {
            $c = ClientsRepository::find($clientId);
            if (is_array($c)) {
                if ($phone === '') {
                    $phone = trim((string)($c['tel'] ?? ''));
                }
                if ($name === '') {
                    $name = trim((string)($c['name'] ?? ''));
                }
                $mail = trim((string)($c['mail'] ?? ''));
            }
        }
        if ($phone === '') {
            return null;
        }
        $created = (int)($row['created'] ?? 0);
        if ($created < 1) {
            $created = time();
        }
        $start = (int)($row['dtstart'] ?? 0);
        $end = (int)($row['dtend'] ?? 0);
        $doctorLocal = (int)($row['id_operator'] ?? 0);
        $doctorExt = $doctorLocal > 0 ? (IdentIdMapRepository::findExtId('staff', $doctorLocal) ?? '') : '';
        $ticket = [
            'Id' => (string)$row['id'],
            'DateAndTime' => date('c', $created),
            'ClientPhone' => $phone,
            'ClientEmail' => $mail !== '' ? $mail : null,
            'FormName' => 'FreeSaaS',
            'ClientFullName' => $name !== '' ? $name : $phone,
            'Comment' => trim((string)($row['descr'] ?? '')),
        ];
        if ($start > 0) {
            $ticket['PlanStart'] = date('c', $start);
            $ticket['PlanEnd'] = date('c', $end > $start ? $end : $start + 1800);
        }
        if ($doctorExt !== '' && ctype_digit($doctorExt)) {
            $ticket['DoctorId'] = (int)$doctorExt;
        }
        return $ticket;
    }
}
