<?php
declare(strict_types=1);

/**
 * Resolve a base_clients row from email/phone/channels without creating clients.
 * Exact = one match (auto-link safe); ambiguous = several; none = no match.
 *
 * Messenger/connector chat ids: pass channel type + value (any ClientChannelsRepository::TYPES
 * entry). Delivery-side maps (bot_links, future connectors) add candidates via EventBus
 * `clients.identity.candidates` — clients does not hardcode Max/Telegram.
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
     *   email?:string,mail?:string,phone?:string,tel?:string,client_id?:int,write_channel?:bool,
     *   channel_type?:string,channel_value?:string,
     *   channels?:list<array{type?:string,value?:string}>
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
        $channels = self::parseChannelHints($in);
        if ($email === '' && strlen($phone) < 10 && $channels === []) {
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
        foreach ($channels as $ch) {
            foreach (self::findIdsByChannel($ch['type'], $ch['value']) as $id) {
                $by[$id] = true;
                if (!isset($matched[$id])) {
                    $matched[$id] = $ch['type'];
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
            self::ensureChannels($id, $email, $phone, $channels);
        }
        return [
            'status' => 'exact',
            'client_id' => $id,
            'matched' => (string)($matched[$id] ?? ''),
            'candidates' => [$id],
        ];
    }

    /**
     * Merge one CRM channel after an external bind (bots, future connectors).
     * $type must be in ClientChannelsRepository::TYPES.
     */
    public static function syncChannel(int $clientId, string $type, string $value): void
    {
        $type = strtolower(trim($type));
        $value = trim($value);
        if ($clientId < 1 || $value === '' || $value === '0') {
            return;
        }
        if (!in_array($type, ClientChannelsRepository::TYPES, true)) {
            return;
        }
        $norm = ClientChannelsRepository::normalize($type, $value);
        if ($norm === '') {
            return;
        }
        self::ensureChannels($clientId, '', '', [[
            'type' => $type,
            'value' => $value,
            'value_norm' => $norm,
        ]]);
    }

    /** @deprecated use syncChannel() */
    public static function syncMessengerChannel(int $clientId, string $platform, string $chatId): void
    {
        self::syncChannel($clientId, $platform, $chatId);
    }

    /** @return list<int> */
    public static function findIdsByChannel(string $type, string $value): array
    {
        $type = strtolower(trim($type));
        $value = trim($value);
        if ($type === '' || $value === '' || $value === '0') {
            return [];
        }
        if (!in_array($type, ClientChannelsRepository::TYPES, true)) {
            return [];
        }
        $norm = ClientChannelsRepository::normalize($type, $value);
        if ($norm === '') {
            return [];
        }
        $ids = [];
        if (ClientChannelsRepository::tableReady()) {
            $st = Database::pdo()->prepare(
                'SELECT DISTINCT c.id FROM base_client_channels ch
                 INNER JOIN base_clients c ON c.id = ch.client_id AND c.enabled = 1
                 WHERE ch.type = ? AND ch.value_norm = ?
                 ORDER BY c.id'
            );
            $st->execute([$type, $norm]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                $ids[(int)$id] = (int)$id;
            }
        }
        $payload = EventBus::emit('clients.identity.candidates', [
            'type' => $type,
            'value' => $value,
            'value_norm' => $norm,
            'client_ids' => array_values($ids),
        ]);
        if (is_array($payload) && is_array($payload['client_ids'] ?? null)) {
            foreach ($payload['client_ids'] as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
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

    /**
     * @param array<string,mixed> $in
     * @return list<array{type:string,value:string,value_norm:string}>
     */
    private static function parseChannelHints(array $in): array
    {
        $raw = [];
        $type = strtolower(trim((string)($in['channel_type'] ?? $in['type'] ?? '')));
        $value = trim((string)($in['channel_value'] ?? $in['value'] ?? ''));
        if ($type !== '' && $value !== '') {
            $raw[] = ['type' => $type, 'value' => $value];
        }
        if (isset($in['channels']) && is_array($in['channels'])) {
            foreach ($in['channels'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $raw[] = [
                    'type' => strtolower(trim((string)($row['type'] ?? ''))),
                    'value' => trim((string)($row['value'] ?? '')),
                ];
            }
        }
        $out = [];
        $seen = [];
        foreach ($raw as $row) {
            $t = $row['type'];
            $v = $row['value'];
            if ($t === '' || $v === '' || $v === '0' || !in_array($t, ClientChannelsRepository::TYPES, true)) {
                continue;
            }
            // email/phone already handled via dedicated fields
            if ($t === 'email' || $t === 'phone') {
                continue;
            }
            $norm = ClientChannelsRepository::normalize($t, $v);
            if ($norm === '' || isset($seen[$t . '|' . $norm])) {
                continue;
            }
            $seen[$t . '|' . $norm] = true;
            $out[] = ['type' => $t, 'value' => $v, 'value_norm' => $norm];
        }
        return $out;
    }

    /**
     * @param list<array{type:string,value:string,value_norm?:string}> $channels
     */
    private static function ensureChannels(int $clientId, string $email, string $phone, array $channels = []): void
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
        foreach ($channels as $ch) {
            $t = (string)($ch['type'] ?? '');
            $v = (string)($ch['value'] ?? '');
            $norm = (string)($ch['value_norm'] ?? ClientChannelsRepository::normalize($t, $v));
            if ($t === '' || $norm === '' || !in_array($t, ClientChannelsRepository::TYPES, true)) {
                continue;
            }
            $rows[] = [
                'type' => $t,
                'value' => $v !== '' ? $v : $norm,
                'value_norm' => $norm,
                'label' => '',
                'is_primary' => 0,
            ];
        }
        if ($rows !== []) {
            ClientChannelsRepository::merge($clientId, $rows);
        }
    }
}
