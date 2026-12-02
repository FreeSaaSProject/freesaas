<?php
declare(strict_types=1);

/**
 * Resolve a base_clients row from email/phone without creating clients.
 * Exact = one match (auto-link safe); ambiguous = several; none = no match.
 */
final class ClientIdentity
{
    public static function normalizeEmail(string $email): string
    {
        $email = trim(mb_strtolower($email));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return '';
        }
        return $email;
    }

    public static function normalizePhone(string $tel): string
    {
        return ClientChannelsRepository::normalize('phone', $tel);
    }

    /**
     * @param array{email?:string,phone?:string,client_id?:int,write_channel?:bool} $in
     * @return array{
     *   status:'exact'|'ambiguous'|'none',
     *   client_id:int,
     *   matched:string,
     *   candidates:list<int>
     * }
     */
    public static function resolve(array $in): array
    {
        $empty = ['status' => 'none', 'client_id' => 0, 'matched' => '', 'candidates' => []];
        $known = (int)($in['client_id'] ?? 0);
        if ($known > 0) {
            if (ClientsRepository::find($known) === null) {
                return $empty;
            }
            return ['status' => 'exact', 'client_id' => $known, 'matched' => 'id', 'candidates' => [$known]];
        }

        $email = self::normalizeEmail((string)($in['email'] ?? $in['mail'] ?? ''));
        $phone = self::normalizePhone((string)($in['phone'] ?? $in['tel'] ?? ''));
        if ($email === '' && (strlen($phone) < 10)) {
            return $empty;
        }

        $by = [];
        $matched = [];
        if ($email !== '') {
            foreach (self::findIdsByEmail($email) as $id) {
                $by[$id] = true;
                $matched[$id] = 'email';
            }
        }
        if (strlen($phone) >= 10) {
            foreach (self::findIdsByPhone($phone) as $id) {
                $by[$id] = true;
                if (!isset($matched[$id])) {
                    $matched[$id] = 'phone';
                }
            }
        }
        $candidates = array_map('intval', array_keys($by));
        sort($candidates);
        if ($candidates === []) {
            return $empty;
        }
        if (count($candidates) > 1) {
            return [
                'status' => 'ambiguous',
                'client_id' => 0,
                'matched' => '',
                'candidates' => $candidates,
            ];
        }
        $id = $candidates[0];
        $write = !array_key_exists('write_channel', $in) || !empty($in['write_channel']);
        if ($write && Auth::can('clients.edit')) {
            self::ensureChannels($id, $email, $phone);
        } elseif ($write && !Auth::check()) {
            // Cron / IMAP poll: no session — still store channel when exact.
            self::ensureChannels($id, $email, $phone);
        }
        return [
            'status' => 'exact',
            'client_id' => $id,
            'matched' => (string)($matched[$id] ?? ''),
            'candidates' => [$id],
        ];
    }

    /** Resolve email for mail linking; never creates a client. */
    public static function resolveEmail(string $email, bool $writeChannel = true): int
    {
        $r = self::resolve(['email' => $email, 'write_channel' => $writeChannel]);
        return $r['status'] === 'exact' ? (int)$r['client_id'] : 0;
    }

    /** @return list<int> */
    public static function findIdsByEmail(string $email): array
    {
        $email = self::normalizeEmail($email);
        if ($email === '' || !Database::tableExists('base_clients')) {
            return [];
        }
        $ids = [];
        $st = Database::pdo()->prepare(
            'SELECT id FROM base_clients WHERE enabled = 1 AND LOWER(TRIM(mail)) = ? ORDER BY id'
        );
        $st->execute([$email]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $ids[(int)$id] = (int)$id;
        }
        if (ClientChannelsRepository::tableReady()) {
            $st = Database::pdo()->prepare(
                'SELECT DISTINCT c.id FROM base_client_channels ch
                 INNER JOIN base_clients c ON c.id = ch.client_id AND c.enabled = 1
                 WHERE ch.type = ? AND ch.value_norm = ?
                 ORDER BY c.id'
            );
            $st->execute(['email', $email]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $ids[(int)$id] = (int)$id;
            }
        }
        return array_values($ids);
    }

    /** @return list<int> */
    public static function findIdsByPhone(string $phone): array
    {
        $phone = self::normalizePhone($phone);
        if (strlen($phone) < 10 || !Database::tableExists('base_clients')) {
            return [];
        }
        $ids = [];
        if (method_exists('ClientsRepository', 'findByPhoneDigits')) {
            $row = ClientsRepository::findByPhoneDigits($phone);
            if (is_array($row) && (int)($row['id'] ?? 0) > 0 && (int)($row['enabled'] ?? 1) === 1) {
                $ids[(int)$row['id']] = (int)$row['id'];
            }
        }
        $st = Database::pdo()->prepare(
            'SELECT id FROM base_clients WHERE enabled = 1 AND tel = ? ORDER BY id'
        );
        $st->execute([$phone]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $ids[(int)$id] = (int)$id;
        }
        // Also try without leading country quirks already normalized.
        if (ClientChannelsRepository::tableReady()) {
            $st = Database::pdo()->prepare(
                'SELECT DISTINCT c.id FROM base_client_channels ch
                 INNER JOIN base_clients c ON c.id = ch.client_id AND c.enabled = 1
                 WHERE ch.type IN (\'phone\',\'whatsapp\') AND ch.value_norm = ?
                 ORDER BY c.id'
            );
            $st->execute([$phone]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $ids[(int)$id] = (int)$id;
            }
        }
        return array_values($ids);
    }

    private static function ensureChannels(int $clientId, string $email, string $phone): void
    {
        if ($clientId < 1 || !ClientChannelsRepository::tableReady()) {
            return;
        }
        $rows = [];
        if ($email !== '') {
            $rows[] = [
                'type' => 'email',
                'value' => $email,
                'value_norm' => $email,
                'label' => '',
                'is_primary' => 0,
            ];
        }
        if (strlen($phone) >= 10) {
            $rows[] = [
                'type' => 'phone',
                'value' => '+' . $phone,
                'value_norm' => $phone,
                'label' => '',
                'is_primary' => 0,
            ];
        }
        if ($rows !== []) {
            ClientChannelsRepository::merge($clientId, $rows);
        }
    }
}
