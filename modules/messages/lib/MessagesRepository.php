<?php
declare(strict_types=1);

final class MessagesRepository
{
    public static function ready(): bool
    {
        return Database::tableExists('base_messages_accounts');
    }

    /** @return array<string,mixed> */
    public static function ensureAccount(int $userId, string $provider, string $extId, string $title): array
    {
        $provider = strtolower(trim($provider));
        $extId = trim($extId);
        if ($userId < 1 || $provider === '' || $extId === '') {
            throw new InvalidArgumentException(t('messages.err.account'));
        }
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_messages_accounts WHERE USER_ID = ? AND PROVIDER = ? AND EXT_ID = ? LIMIT 1'
        );
        $st->execute([$userId, $provider, $extId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $now = time();
        if (is_array($row)) {
            if ($title !== '' && (string)$row['TITLE'] !== $title) {
                Database::pdo()->prepare('UPDATE base_messages_accounts SET TITLE = ?, UPDATED_AT = ? WHERE ID = ? AND USER_ID = ?')
                    ->execute([mb_substr($title, 0, 190, 'UTF-8'), $now, (int)$row['ID'], $userId]);
                $row['TITLE'] = $title;
            }
            return $row;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_messages_accounts (USER_ID, PROVIDER, EXT_ID, TITLE, STATUS, CAPS_JSON, CREATED_AT, UPDATED_AT)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$userId, $provider, $extId, mb_substr($title !== '' ? $title : $extId, 0, 190, 'UTF-8'), 'ready', '{}', $now, $now]);
        $id = (int)Database::pdo()->lastInsertId();
        $found = self::account($userId, $id);
        if ($found === null) {
            throw new RuntimeException(t('messages.err.account'));
        }
        return $found;
    }

    /**
     * Bind an account to one window, or clear the bind when $hostId is 0.
     * One window belongs to one account.
     */
    public static function bindSlot(int $userId, int $accountId, int $hostId, string $slot): void
    {
        $account = self::account($userId, $accountId);
        if ($account === null) {
            throw new InvalidArgumentException(t('messages.err.account'));
        }
        if (!Database::columnExists('base_messages_accounts', 'SLOT')) {
            throw new RuntimeException(t('messages.err.slot'));
        }
        $slot = strtolower(trim($slot));
        if ($hostId < 1) {
            Database::pdo()->prepare(
                'UPDATE base_messages_accounts SET EDGE_HOST_ID = 0, SLOT = ?, UPDATED_AT = ? WHERE ID = ? AND USER_ID = ?'
            )->execute(['', time(), $accountId, $userId]);
            return;
        }
        if ($slot === '' || !preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $slot)) {
            throw new InvalidArgumentException(t('messages.err.slot'));
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_messages_accounts WHERE EDGE_HOST_ID = ? AND SLOT = ? AND ID <> ? LIMIT 1'
        );
        $st->execute([$hostId, $slot, $accountId]);
        if ((int)$st->fetchColumn() > 0) {
            throw new InvalidArgumentException(t('messages.err.slot_taken'));
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_accounts SET EDGE_HOST_ID = ?, SLOT = ?, UPDATED_AT = ? WHERE ID = ? AND USER_ID = ?'
        )->execute([$hostId, $slot, time(), $accountId, $userId]);
    }

    /**
     * Host windows already bound to an account. The key is host id and slot.
     *
     * @return array<string, array{account_id:int,user_id:int}>
     */
    public static function boundSlots(): array
    {
        if (!Database::columnExists('base_messages_accounts', 'SLOT')) {
            return [];
        }
        $st = Database::pdo()->query(
            'SELECT ID, USER_ID, EDGE_HOST_ID, SLOT FROM base_messages_accounts WHERE EDGE_HOST_ID > 0 AND SLOT <> \'\''
        );
        $out = [];
        foreach ($st ? ($st->fetchAll(PDO::FETCH_ASSOC) ?: []) : [] as $row) {
            $key = (int)$row['EDGE_HOST_ID'] . ':' . (string)$row['SLOT'];
            $out[$key] = [
                'account_id' => (int)$row['ID'],
                'user_id' => (int)$row['USER_ID'],
            ];
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function account(int $userId, int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_accounts WHERE ID = ? AND USER_ID = ? LIMIT 1');
        $st->execute([$id, $userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function accounts(int $userId): array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_accounts WHERE USER_ID = ? ORDER BY ID');
        $st->execute([$userId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return array<string,mixed>|null */
    public static function chat(int $userId, int $id): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_chats WHERE ID = ? AND USER_ID = ? LIMIT 1');
        $st->execute([$id, $userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return array<string,mixed>|null */
    public static function chatByExt(int $accountId, string $extId): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_chats WHERE ACCOUNT_ID = ? AND EXT_ID = ? LIMIT 1');
        $st->execute([$accountId, $extId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array{q?:string,unread?:bool,kind?:string,account_id?:int} $filter
     * @return list<array<string,mixed>>
     */
    public static function chats(int $userId, array $filter = []): array
    {
        $sql = 'SELECT c.*, a.PROVIDER, a.TITLE AS ACCOUNT_TITLE, a.EXT_ID AS ACCOUNT_EXT
                FROM base_messages_chats c
                INNER JOIN base_messages_accounts a ON a.ID = c.ACCOUNT_ID
                WHERE c.USER_ID = ?';
        $args = [$userId];
        $q = trim((string)($filter['q'] ?? ''));
        if ($q !== '') {
            $sql .= ' AND (c.TITLE LIKE ? OR c.LAST_PREVIEW LIKE ?)';
            $like = '%' . $q . '%';
            $args[] = $like;
            $args[] = $like;
        }
        if (!empty($filter['unread'])) {
            $sql .= ' AND c.UNREAD > 0';
        }
        $kind = (string)($filter['kind'] ?? '');
        if (in_array($kind, ['direct', 'group', 'bot', 'channel'], true)) {
            $sql .= ' AND c.KIND = ?';
            $args[] = $kind;
        }
        $accountId = (int)($filter['account_id'] ?? 0);
        if ($accountId > 0) {
            $sql .= ' AND c.ACCOUNT_ID = ?';
            $args[] = $accountId;
        }
        if (Database::columnExists('base_messages_chats', 'CONNECTED') && Database::columnExists('base_messages_accounts', 'INGEST_MODE')) {
            if (!empty($filter['connected_only'])) {
                $sql .= ' AND c.CONNECTED = 1';
            } else {
                $sql .= ' AND (a.INGEST_MODE <> ? OR c.CONNECTED = 1)';
                $args[] = 'connected';
            }
        }
        $sql .= ' ORDER BY c.LAST_AT DESC, c.ID DESC LIMIT 200';
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array{before_at?:int,before_id?:int,after_at?:int,limit?:int} $page
     * @return list<array<string,mixed>>
     */
    public static function messages(int $userId, int $chatId, array $page = []): array
    {
        $limit = max(1, min(100, (int)($page['limit'] ?? 40)));
        $sql = 'SELECT * FROM base_messages_items WHERE USER_ID = ? AND CHAT_ID = ?';
        $args = [$userId, $chatId];
        $beforeAt = (int)($page['before_at'] ?? 0);
        $beforeId = (int)($page['before_id'] ?? 0);
        if ($beforeAt > 0) {
            $sql .= ' AND (SENT_AT < ? OR (SENT_AT = ? AND ID < ?))';
            $args[] = $beforeAt;
            $args[] = $beforeAt;
            $args[] = $beforeId > 0 ? $beforeId : PHP_INT_MAX;
        }
        $afterAt = (int)($page['after_at'] ?? 0);
        if ($afterAt > 0) {
            $sql .= ' AND SENT_AT >= ?';
            $args[] = $afterAt;
        }
        $sql .= ' ORDER BY SENT_AT DESC, ID DESC LIMIT ' . $limit;
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_reverse($rows);
    }

    public static function messageCount(int $userId, int $chatId): int
    {
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_messages_items WHERE USER_ID = ? AND CHAT_ID = ?'
        );
        $st->execute([$userId, $chatId]);
        return (int)$st->fetchColumn();
    }

    /** @return array<string,mixed>|null */
    public static function oldestMessage(int $userId, int $chatId): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_messages_items WHERE USER_ID = ? AND CHAT_ID = ? ORDER BY SENT_AT ASC, ID ASC LIMIT 1'
        );
        $st->execute([$userId, $chatId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function contactMessages(int $userId, int $contactId, array $page = []): array
    {
        $limit = max(1, min(100, (int)($page['limit'] ?? 40)));
        $st = Database::pdo()->prepare(
            'SELECT m.*, c.KIND, c.TITLE AS CHAT_TITLE, a.PROVIDER, a.TITLE AS ACCOUNT_TITLE
             FROM base_messages_items m
             INNER JOIN base_messages_chats c ON c.ID = m.CHAT_ID
             INNER JOIN base_messages_accounts a ON a.ID = m.ACCOUNT_ID
             WHERE m.USER_ID = ? AND c.CONTACT_ID = ?
               AND (a.INGEST_MODE <> \'connected\' OR c.CONNECTED = 1)
             ORDER BY m.SENT_AT DESC, m.ID DESC
             LIMIT ' . $limit
        );
        $st->execute([$userId, $contactId]);
        return array_reverse($st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /** @return list<array<string,mixed>> */
    public static function searchMessages(int $userId, string $q, int $limit = 40): array
    {
        $q = trim($q);
        if ($q === '') {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $st = Database::pdo()->prepare(
            'SELECT m.ID, m.CHAT_ID, m.TEXT, m.SENT_AT, m.SENDER_NAME, c.TITLE AS CHAT_TITLE, a.PROVIDER
             FROM base_messages_items m
             INNER JOIN base_messages_chats c ON c.ID = m.CHAT_ID
             INNER JOIN base_messages_accounts a ON a.ID = m.ACCOUNT_ID
             WHERE m.USER_ID = ? AND m.DELETED = 0 AND m.TEXT LIKE ?
               AND (a.INGEST_MODE <> \'connected\' OR c.CONNECTED = 1)
             ORDER BY m.SENT_AT DESC LIMIT ' . $limit
        );
        $st->execute([$userId, '%' . $q . '%']);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /** @return list<array<string,mixed>> */
    public static function reactions(int $messageId): array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_reactions WHERE MESSAGE_ID = ? ORDER BY ID');
        $st->execute([$messageId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function markLocalRead(int $userId, int $chatId): void
    {
        Database::pdo()->prepare('UPDATE base_messages_chats SET UNREAD = 0 WHERE ID = ? AND USER_ID = ?')
            ->execute([$chatId, $userId]);
    }

    /** @return array<string,mixed>|null */
    public static function draft(int $userId, int $chatId): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_drafts WHERE USER_ID = ? AND CHAT_ID = ? LIMIT 1');
        $st->execute([$userId, $chatId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function saveDraft(int $userId, int $chatId, string $text, string $replyTo): void
    {
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_messages_drafts (USER_ID, CHAT_ID, TEXT, REPLY_TO, UPDATED_AT)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE TEXT = VALUES(TEXT), REPLY_TO = VALUES(REPLY_TO), UPDATED_AT = VALUES(UPDATED_AT)'
        )->execute([$userId, $chatId, $text, $replyTo, $now]);
    }
}
