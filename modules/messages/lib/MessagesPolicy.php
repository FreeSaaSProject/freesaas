<?php
declare(strict_types=1);

/**
 * Which chats an account stores. FreeSaaS pushes the list to the worker.
 * The worker does not poll the server for it.
 */
final class MessagesPolicy
{
    public const ALL = 'all';
    public const CONNECTED = 'connected';

    /** @param array<string,mixed> $account */
    public static function mode(array $account): string
    {
        $mode = strtolower(trim((string)($account['INGEST_MODE'] ?? self::ALL)));
        return $mode === self::CONNECTED ? self::CONNECTED : self::ALL;
    }

    /**
     * @param array<string,mixed> $account
     * @param array<string,mixed> $chat
     */
    public static function accepts(array $account, array $chat, bool $connecting): bool
    {
        if ($connecting || self::mode($account) !== self::CONNECTED) {
            return true;
        }
        $ext = trim((string)($chat['ext_id'] ?? $chat['EXT_ID'] ?? ''));
        if ($ext === '') {
            return false;
        }
        $existing = MessagesRepository::chatByExt((int)$account['ID'], $ext);
        return is_array($existing) && (int)($existing['CONNECTED'] ?? 0) === 1;
    }

    /** @param array<string,mixed> $chat */
    public static function chatOpen(array $chat): bool
    {
        $account = MessagesRepository::account((int)$chat['USER_ID'], (int)$chat['ACCOUNT_ID']);
        if ($account === null) {
            return false;
        }
        if (self::mode($account) !== self::CONNECTED) {
            return true;
        }
        return (int)($chat['CONNECTED'] ?? 0) === 1;
    }

    /**
     * @param array<string,mixed> $account
     * @return list<string>
     */
    public static function connectedExts(array $account): array
    {
        if (!Database::columnExists('base_messages_chats', 'CONNECTED')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT EXT_ID FROM base_messages_chats WHERE ACCOUNT_ID = ? AND USER_ID = ? AND CONNECTED = 1 ORDER BY ID'
        );
        $st->execute([(int)$account['ID'], (int)$account['USER_ID']]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $ext) {
            $ext = trim((string)$ext);
            if ($ext !== '') {
                $out[] = $ext;
            }
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $account
     * @return list<array<string,mixed>>
     */
    public static function connectedChats(int $userId, int $accountId): array
    {
        $account = MessagesRepository::account($userId, $accountId);
        if ($account === null) {
            return [];
        }
        return MessagesRepository::chats($userId, ['account_id' => $accountId, 'connected_only' => true]);
    }

    public static function markConnected(int $userId, int $chatId): void
    {
        if (!Database::columnExists('base_messages_chats', 'CONNECTED')) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_chats SET CONNECTED = 1 WHERE ID = ? AND USER_ID = ?'
        )->execute([$chatId, $userId]);
    }

    /**
     * Switch ingest mode. $keepCurrent is used only when entering connected mode.
     *
     * @return array<string,mixed>
     */
    public static function setMode(int $userId, int $accountId, string $mode, bool $keepCurrent): array
    {
        $account = MessagesRepository::account($userId, $accountId);
        if ($account === null) {
            throw new InvalidArgumentException(t('messages.err.account'));
        }
        $mode = $mode === self::CONNECTED ? self::CONNECTED : self::ALL;
        $previous = self::mode($account);
        if ($mode === self::CONNECTED && $previous !== self::CONNECTED) {
            if ($keepCurrent) {
                Database::pdo()->prepare(
                    'UPDATE base_messages_chats SET CONNECTED = 1 WHERE ACCOUNT_ID = ? AND USER_ID = ?'
                )->execute([$accountId, $userId]);
            } else {
                self::dropAccountChats($userId, $accountId);
            }
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_accounts SET INGEST_MODE = ?, UPDATED_AT = ? WHERE ID = ? AND USER_ID = ?'
        )->execute([$mode, time(), $accountId, $userId]);
        $fresh = MessagesRepository::account($userId, $accountId);
        if ($fresh === null) {
            throw new RuntimeException(t('messages.err.account'));
        }
        self::push($fresh);
        return $fresh;
    }

    public static function disconnect(int $userId, int $chatId): void
    {
        $chat = MessagesOwner::requireOwned(MessagesRepository::chat($userId, $chatId));
        self::dropChat($userId, $chat);
        $account = MessagesRepository::account($userId, (int)$chat['ACCOUNT_ID']);
        if ($account !== null) {
            self::push($account);
        }
    }

    /** Disconnect every connected chat of this owner and delete the stored messages. */
    public static function disconnectAll(int $userId): int
    {
        $sql = 'SELECT * FROM base_messages_chats WHERE USER_ID = ?';
        if (Database::columnExists('base_messages_chats', 'CONNECTED')) {
            $sql .= ' AND CONNECTED = 1';
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute([$userId]);
        $done = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $chat) {
            if (!is_array($chat)) {
                continue;
            }
            self::dropChat($userId, $chat);
            $done++;
        }
        foreach (MessagesRepository::accounts($userId) as $account) {
            self::push($account);
        }
        return $done;
    }

    public static function dropAccountChats(int $userId, int $accountId): void
    {
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_messages_chats WHERE USER_ID = ? AND ACCOUNT_ID = ?'
        );
        $st->execute([$userId, $accountId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $chat) {
            if (is_array($chat)) {
                self::dropChat($userId, $chat);
            }
        }
    }

    /** @param array<string,mixed> $account */
    public static function push(array $account): void
    {
        $provider = (string)($account['PROVIDER'] ?? '');
        if ($provider === '' || $provider === 'sim') {
            return;
        }
        EventBus::emit('messages.provider.policy', [
            'provider' => $provider,
            'account' => $account,
            'mode' => self::mode($account),
            'chats' => self::mode($account) === self::CONNECTED ? self::connectedExts($account) : [],
            'handled' => false,
            'ok' => false,
        ]);
    }

    /** @param array<string,mixed> $chat */
    private static function dropChat(int $userId, array $chat): void
    {
        $chatId = (int)$chat['ID'];
        $pdo = Database::pdo();
        $ids = $pdo->prepare('SELECT ID FROM base_messages_items WHERE USER_ID = ? AND CHAT_ID = ?');
        $ids->execute([$userId, $chatId]);
        $messageIds = array_map('intval', $ids->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($messageIds !== []) {
            $in = implode(',', $messageIds);
            $pdo->exec('DELETE FROM base_messages_reactions WHERE USER_ID = ' . $userId . ' AND MESSAGE_ID IN (' . $in . ')');
            MessagesPhotos::dropMessages($userId, $messageIds);
            $pdo->exec('DELETE FROM base_messages_attachments WHERE USER_ID = ' . $userId . ' AND MESSAGE_ID IN (' . $in . ')');
        }
        $pdo->prepare('DELETE FROM base_messages_items WHERE USER_ID = ? AND CHAT_ID = ?')->execute([$userId, $chatId]);
        $pdo->prepare('DELETE FROM base_messages_participants WHERE USER_ID = ? AND CHAT_ID = ?')->execute([$userId, $chatId]);
        $pdo->prepare('DELETE FROM base_messages_drafts WHERE USER_ID = ? AND CHAT_ID = ?')->execute([$userId, $chatId]);
        $pdo->prepare('DELETE FROM base_messages_outbox WHERE USER_ID = ? AND CHAT_ID = ?')->execute([$userId, $chatId]);
        $pdo->prepare('DELETE FROM base_messages_sync WHERE USER_ID = ? AND ACCOUNT_ID = ? AND CHAT_EXT = ?')
            ->execute([$userId, (int)$chat['ACCOUNT_ID'], (string)$chat['EXT_ID']]);
        $pdo->prepare('UPDATE base_messages_contact_links SET CHAT_ID = 0 WHERE USER_ID = ? AND CHAT_ID = ?')
            ->execute([$userId, $chatId]);
        $pdo->prepare('DELETE FROM base_messages_chats WHERE USER_ID = ? AND ID = ?')->execute([$userId, $chatId]);
    }
}
