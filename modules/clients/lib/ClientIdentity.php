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
     * @param array{
     *   email?:string,phone?:string,client_id?:int,write_channel?:bool,
     *   max?:string,max_user_id?:string,telegram?:string,telegram_chat_id?:string
     * } $in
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
        $max = self::normalizeMessenger('max', (string)($in['max'] ?? $in['max_user_id'] ?? ''));
        $telegram = self::normalizeMessenger('telegram', (string)($in['telegram'] ?? $in['telegram_chat_id'] ?? ''));
        if ($email === '' && strlen($phone) < 10 && $max === '' && $telegram === '') {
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
        if ($max !== '') {
            foreach (self::findIdsByMessenger('max', $max) as $id) {
                $by[$id] = true;
                if (!isset($matched[$id])) {
                    $matched[$id] = 'max';
                }
            }
        }
        if ($telegram !== '') {
            foreach (self::findIdsByMessenger('telegram', $telegram) as $id) {
                $by[$id] = true;
                if (!isset($matched[$id])) {
                    $matched[$id] = 'telegram';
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
        if ($write && (Auth::can('clients.edit') || !Auth::check())) {
            // Cron / IMAP / webhook: no session — still store channel when exact.
            self::ensureChannels($id, $email, $phone, $max, $telegram);
        }
        return [
            'status' => 'exact',
            'client_id' => $id,
            'matched' => (string)($matched[$id] ?? ''),
            'candidates' => [$id],
        ];
    }

    /** After a successful base_bot_links bind — merge CRM channel without duplicates. */
    public static function syncMessengerChannel(int $clientId, string $platform, string $chatId): void
    {
        $platform = strtolower(trim($platform));
        if ($clientId < 1 || ($platform !== 'max' && $platform !== 'telegram')) {
            return;
        }
        $norm = self::normalizeMessenger($platform, $chatId);
        if ($norm === '') {
            return;
        }
        self::ensureChannels(
            $clientId,
            '',
            '',
            $platform === 'max' ? $norm : '',
            $platform === 'telegram' ? $norm : ''
        );
    }

    public static function normalizeMessenger(string $platform, string $value): string
    {
        $platform = strtolower(trim($platform));
        $value = trim($value);
        if ($value === '' || $value === '0') {
            return '';
        }
        if ($platform === 'telegram' || $platform === 'max') {
            return ClientChannelsRepository::normalize($platform, $value);
        }
        return '';
    }

    /** @return list<int> */
    public static function findIdsByMessenger(string $platform, string $chatOrUsername): array
    {
        $platform = strtolower(trim($platform));
        $norm = self::normalizeMessenger($platform, $chatOrUsername);
        if ($norm === '' || ($platform !== 'max' && $platform !== 'telegram')) {
            return [];
        }
        $ids = [];
        if (class_exists('BotLinksRepository', false) && BotLinksRepository::tableReady()) {
            $col = $platform === 'max' ? 'max_user_id' : 'telegram_chat_id';
            $st = Database::pdo()->prepare(
                'SELECT ID_ENTITY FROM base_bot_links WHERE BOT_SOURCE = ? AND `' . $col . '` = ? ORDER BY ID_ENTITY'
            );
            $st->execute([BotLinksRepository::SOURCE_CLIENT, $norm]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        if (ClientChannelsRepository::tableReady()) {
            $st = Database::pdo()->prepare(
                'SELECT DISTINCT c.id FROM base_client_channels ch
                 INNER JOIN base_clients c ON c.id = ch.client_id AND c.enabled = 1
                 WHERE ch.type = ? AND ch.value_norm = ?
                 ORDER BY c.id'
            );
            $st->execute([$platform, $norm]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $ids[(int)$id] = (int)$id;
            }
        }
        return array_values($ids);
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

    private static function ensureChannels(
        int $clientId,
        string $email,
        string $phone,
        string $max = '',
        string $telegram = ''
    ): void {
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
        if ($max !== '') {
            $rows[] = [
                'type' => 'max',
                'value' => $max,
                'value_norm' => $max,
                'label' => '',
                'is_primary' => 0,
            ];
        }
        if ($telegram !== '') {
            $rows[] = [
                'type' => 'telegram',
                'value' => $telegram,
                'value_norm' => ClientChannelsRepository::normalize('telegram', $telegram),
                'label' => '',
                'is_primary' => 0,
            ];
        }
        if ($rows !== []) {
            ClientChannelsRepository::merge($clientId, $rows);
        }
    }
}
