<?php
declare(strict_types=1);

/** Inbound/outbound messenger lines for ClientContext (base_bot_inbound). */
final class BotInboundRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_bot_inbound');
    }

    /**
     * @param array{
     *   platform:string,bot_code?:string,chat_id?:string,client_id?:int,news_id?:int,
     *   direction?:string,text?:string,external_mid?:string,dt?:int
     * } $row
     */
    public static function add(array $row): int
    {
        if (!self::tableReady()) {
            return 0;
        }
        $platform = strtolower(trim((string)($row['platform'] ?? '')));
        if ($platform === '') {
            return 0;
        }
        $dir = strtolower(trim((string)($row['direction'] ?? 'in')));
        if ($dir !== 'out') {
            $dir = 'in';
        }
        $text = (string)($row['text'] ?? '');
        $mid = mb_substr(trim((string)($row['external_mid'] ?? '')), 0, 128);
        if ($mid !== '') {
            $st = Database::pdo()->prepare(
                'SELECT ID FROM base_bot_inbound WHERE PLATFORM = ? AND EXTERNAL_MID = ? LIMIT 1'
            );
            $st->execute([$platform, $mid]);
            $existing = (int)$st->fetchColumn();
            if ($existing > 0) {
                return $existing;
            }
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_bot_inbound
             (PLATFORM, BOT_CODE, CHAT_ID, CLIENT_ID, NEWS_ID, DIRECTION, TEXT, EXTERNAL_MID, DTCREATE)
             VALUES (?,?,?,?,?,?,?,?,?)'
        );
        $st->execute([
            $platform,
            mb_substr(trim((string)($row['bot_code'] ?? '')), 0, 32),
            mb_substr(trim((string)($row['chat_id'] ?? '')), 0, 64),
            max(0, (int)($row['client_id'] ?? 0)),
            max(0, (int)($row['news_id'] ?? 0)),
            $dir,
            $text,
            $mid,
            (int)($row['dt'] ?? time()),
        ]);
        return (int)Database::pdo()->lastInsertId();
    }

    public static function setNewsId(int $id, int $newsId): void
    {
        if ($id < 1 || $newsId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('UPDATE base_bot_inbound SET NEWS_ID = ? WHERE ID = ?')->execute([$newsId, $id]);
    }

    public static function setClientId(int $id, int $clientId): void
    {
        if ($id < 1 || $clientId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('UPDATE base_bot_inbound SET CLIENT_ID = ? WHERE ID = ?')->execute([$clientId, $id]);
    }

    /** Attach client_id to prior unlinked lines for this chat. */
    public static function backfillClientId(string $platform, string $chatId, int $clientId): int
    {
        $platform = strtolower(trim($platform));
        $chatId = mb_substr(trim($chatId), 0, 64);
        if ($platform === '' || $chatId === '' || $clientId < 1 || !self::tableReady()) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_bot_inbound SET CLIENT_ID = ?
             WHERE PLATFORM = ? AND CHAT_ID = ? AND CLIENT_ID = 0'
        );
        $st->execute([$clientId, $platform, $chatId]);
        return $st->rowCount();
    }

    /** Open messenger handoff ticket for client (SHORT marker). */
    public static function findOpenTicket(int $clientId): int
    {
        if ($clientId < 1 || !Database::tableExists('base_news')) {
            return 0;
        }
        $short = self::ticketShort($clientId);
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_news
             WHERE TYPE = 2 AND HAS_CHILDREN = 0 AND DISABLED = 0 AND SHORT = ?
               AND STATUS IN (0,1)
             ORDER BY ID DESC LIMIT 1'
        );
        $st->execute([$short]);
        return (int)$st->fetchColumn();
    }

    public static function ticketShort(int $clientId): string
    {
        return '[messenger:' . max(0, $clientId) . ']';
    }

    public static function parseTicketClientId(string $short): int
    {
        if (preg_match('/^\[messenger:(\d+)\]$/', trim($short), $m)) {
            return (int)$m[1];
        }
        return 0;
    }

    /** @return list<array<string,mixed>> */
    public static function listForClient(int $clientId, int $limit = 80): array
    {
        if ($clientId < 1 || !self::tableReady()) {
            return [];
        }
        $limit = max(1, min(200, $limit));
        $st = Database::pdo()->prepare(
            'SELECT ID, PLATFORM, BOT_CODE, CHAT_ID, CLIENT_ID, NEWS_ID, DIRECTION, TEXT, EXTERNAL_MID, DTCREATE
             FROM base_bot_inbound WHERE CLIENT_ID = ?
             ORDER BY DTCREATE DESC, ID DESC LIMIT ' . $limit
        );
        $st->execute([$clientId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}
