<?php
declare(strict_types=1);

/**
 * Outbound queue. STATUS: 1 pending, 2 leased, 3 sent, 4 unknown, 5 failed.
 * A lost acknowledgement becomes unknown and is not retried blindly.
 */
final class MessagesOutbox
{
    public const PENDING = 1;
    public const LEASED = 2;
    public const SENT = 3;
    public const UNKNOWN = 4;
    public const FAILED = 5;

    public static function enqueue(int $userId, int $chatId, string $text, string $replyTo = ''): array
    {
        $chat = MessagesOwner::requireOwned(MessagesRepository::chat($userId, $chatId));
        if (!MessagesPolicy::chatOpen($chat)) {
            throw new RuntimeException(t('messages.err.disconnected'));
        }
        $caps = MessagesIngest::chatCaps($chat);
        if (empty($caps['send']) || !empty($caps['readonly'])) {
            throw new RuntimeException(t('messages.err.readonly'));
        }
        $text = trim($text);
        if ($text === '') {
            throw new InvalidArgumentException(t('messages.err.empty'));
        }
        $account = MessagesRepository::account($userId, (int)$chat['ACCOUNT_ID']);
        if ($account === null) {
            throw new RuntimeException(t('messages.err.account'));
        }
        $opId = bin2hex(random_bytes(16));
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_messages_outbox
                (USER_ID, ACCOUNT_ID, CHAT_ID, OP_ID, TEXT, REPLY_TO, STATUS, LEASE_UNTIL, LEASE_DEVICE, PROVIDER_MSG_ID, ERROR, CREATED_AT, UPDATED_AT)
             VALUES (?, ?, ?, ?, ?, ?, ?, 0, 0, ?, ?, ?, ?)'
        )->execute([
            $userId, (int)$chat['ACCOUNT_ID'], $chatId, $opId, $text, mb_substr($replyTo, 0, 128, 'UTF-8'),
            self::PENDING, '', '', $now, $now,
        ]);
        $row = self::byOp($opId);
        if ($row === null) {
            throw new RuntimeException(t('messages.err.send'));
        }
        $provider = MessagesProviders::get((string)$account['PROVIDER']);
        $delivery = is_array($provider) ? (string)($provider['delivery'] ?? '') : '';
        if ($delivery === 'api' || $delivery === 'edge') {
            self::deliverNow($account, $chat, $row);
            $row = self::byOp($opId) ?? $row;
        }
        return $row;
    }

    /**
     * Agent-facing send result. Text stays out: the caller already sent it.
     *
     * @param array<string,mixed> $row
     * @return array{ok:bool,chat_id:int,status:int,error:string,provider_msg_id:string}
     */
    public static function agentResult(array $row): array
    {
        $status = (int)($row['STATUS'] ?? 0);
        $error = trim((string)($row['ERROR'] ?? ''));
        return [
            'ok' => $status === self::SENT,
            'chat_id' => (int)($row['CHAT_ID'] ?? 0),
            'status' => $status,
            'error' => $error,
            'provider_msg_id' => (string)($row['PROVIDER_MSG_ID'] ?? ''),
        ];
    }

    /** @return list<array<string,mixed>> */
    public static function lease(array $device, int $limit = 10): array
    {
        self::expireLeases((int)$device['ACCOUNT_ID']);
        $limit = max(1, min(20, $limit));
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_messages_outbox
             WHERE ACCOUNT_ID = ? AND USER_ID = ? AND STATUS = ?
             ORDER BY ID ASC LIMIT ' . $limit
        );
        $st->execute([(int)$device['ACCOUNT_ID'], (int)$device['USER_ID'], self::PENDING]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $until = time() + 60;
        $out = [];
        foreach ($rows as $row) {
            $upd = Database::pdo()->prepare(
                'UPDATE base_messages_outbox SET STATUS = ?, LEASE_UNTIL = ?, LEASE_DEVICE = ?, UPDATED_AT = ?
                 WHERE ID = ? AND STATUS = ?'
            );
            $upd->execute([self::LEASED, $until, (int)$device['ID'], time(), (int)$row['ID'], self::PENDING]);
            if ($upd->rowCount() < 1) {
                continue;
            }
            $chat = MessagesRepository::chat((int)$row['USER_ID'], (int)$row['CHAT_ID']);
            $row['STATUS'] = self::LEASED;
            $row['chat_ext'] = is_array($chat) ? (string)$chat['EXT_ID'] : '';
            $out[] = $row;
        }
        return $out;
    }

    public static function ack(array $device, string $opId, bool $ok, string $providerMsgId, string $error = ''): void
    {
        $row = self::byOp($opId);
        if ($row === null || (int)$row['USER_ID'] !== (int)$device['USER_ID'] || (int)$row['ACCOUNT_ID'] !== (int)$device['ACCOUNT_ID']) {
            throw new RuntimeException(t('messages.err.not_found'));
        }
        if ((int)$row['STATUS'] === self::SENT) {
            return;
        }
        if (!$ok) {
            Database::pdo()->prepare(
                'UPDATE base_messages_outbox SET STATUS = ?, ERROR = ?, UPDATED_AT = ? WHERE ID = ?'
            )->execute([self::FAILED, mb_substr($error, 0, 255, 'UTF-8'), time(), (int)$row['ID']]);
            return;
        }
        if ($providerMsgId === '') {
            Database::pdo()->prepare(
                'UPDATE base_messages_outbox SET STATUS = ?, ERROR = ?, UPDATED_AT = ? WHERE ID = ?'
            )->execute([self::UNKNOWN, 'missing_provider_id', time(), (int)$row['ID']]);
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_outbox SET STATUS = ?, PROVIDER_MSG_ID = ?, ERROR = ?, UPDATED_AT = ? WHERE ID = ?'
        )->execute([self::SENT, mb_substr($providerMsgId, 0, 128, 'UTF-8'), '', time(), (int)$row['ID']]);
    }

    public static function reconcile(int $userId, string $opId, string $providerMsgId): void
    {
        $row = self::byOp($opId);
        if ($row === null || (int)$row['USER_ID'] !== $userId) {
            return;
        }
        if (in_array((int)$row['STATUS'], [self::SENT], true)) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_outbox SET STATUS = ?, PROVIDER_MSG_ID = ?, ERROR = ?, UPDATED_AT = ? WHERE ID = ?'
        )->execute([self::SENT, mb_substr($providerMsgId, 0, 128, 'UTF-8'), '', time(), (int)$row['ID']]);
    }

    public static function reconcileOutgoing(int $userId, int $chatId, string $text, string $providerMsgId, int $sentAt): void
    {
        $text = trim($text);
        $providerMsgId = trim($providerMsgId);
        if ($text === '' || $providerMsgId === '') {
            return;
        }
        $from = max(0, $sentAt - 900);
        $to = $sentAt + 120;
        $st = Database::pdo()->prepare(
            'SELECT OP_ID FROM base_messages_outbox
             WHERE USER_ID = ? AND CHAT_ID = ? AND TEXT = ? AND STATUS IN (?, ?, ?)
               AND CREATED_AT >= ? AND CREATED_AT <= ?
             ORDER BY ID ASC LIMIT 1'
        );
        $st->execute([
            $userId, $chatId, $text, self::PENDING, self::LEASED, self::UNKNOWN, $from, $to,
        ]);
        $opId = trim((string)$st->fetchColumn());
        if ($opId !== '') {
            self::reconcile($userId, $opId, $providerMsgId);
        }
    }

    public static function settleChat(int $userId, int $chatId): void
    {
        foreach (self::forChat($userId, $chatId) as $row) {
            $status = (int)$row['STATUS'];
            if (!in_array($status, [self::PENDING, self::LEASED, self::UNKNOWN], true)) {
                continue;
            }
            $st = Database::pdo()->prepare(
                'SELECT EXT_ID, SENT_AT FROM base_messages_items
                 WHERE USER_ID = ? AND CHAT_ID = ? AND DIRECTION = ? AND TEXT = ? AND SENT_AT >= ?
                 ORDER BY SENT_AT ASC, ID ASC LIMIT 1'
            );
            $st->execute([
                $userId, $chatId, 'out', (string)$row['TEXT'], max(0, (int)$row['CREATED_AT'] - 30),
            ]);
            $found = $st->fetch(PDO::FETCH_ASSOC);
            if (!is_array($found)) {
                continue;
            }
            self::reconcile($userId, (string)$row['OP_ID'], (string)$found['EXT_ID']);
        }
    }

    public static function expireLeases(int $accountId): void
    {
        Database::pdo()->prepare(
            'UPDATE base_messages_outbox SET STATUS = ?, ERROR = ?, UPDATED_AT = ?
             WHERE ACCOUNT_ID = ? AND STATUS = ? AND LEASE_UNTIL > 0 AND LEASE_UNTIL < ?'
        )->execute([self::UNKNOWN, 'lease_expired', time(), $accountId, self::LEASED, time()]);
    }

    /** @return array<string,mixed>|null */
    public static function byOp(string $opId): ?array
    {
        $st = Database::pdo()->prepare('SELECT * FROM base_messages_outbox WHERE OP_ID = ? LIMIT 1');
        $st->execute([$opId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** @return list<array<string,mixed>> */
    public static function forChat(int $userId, int $chatId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT * FROM base_messages_outbox WHERE USER_ID = ? AND CHAT_ID = ? AND STATUS <> ? ORDER BY ID'
        );
        $st->execute([$userId, $chatId, self::SENT]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * @param array<string,mixed> $account
     * @param array<string,mixed> $chat
     * @param array<string,mixed> $row
     */
    private static function deliverNow(array $account, array $chat, array $row): void
    {
        $payload = EventBus::emit('messages.provider.send', [
            'provider' => (string)$account['PROVIDER'],
            'account' => $account,
            'chat' => $chat,
            'outbox' => $row,
            'handled' => false,
            'ok' => false,
            'provider_msg_id' => '',
            'error' => '',
        ]);
        if (empty($payload['handled'])) {
            Database::pdo()->prepare(
                'UPDATE base_messages_outbox SET STATUS = ?, ERROR = ?, UPDATED_AT = ? WHERE ID = ?'
            )->execute([self::FAILED, 'provider_unhandled', time(), (int)$row['ID']]);
            return;
        }
        if (empty($payload['ok']) || (string)($payload['provider_msg_id'] ?? '') === '') {
            $error = mb_substr((string)($payload['error'] ?? 'unconfirmed'), 0, 255, 'UTF-8');
            $failed = in_array($error, ['send_disabled', 'send_failed', 'unknown_chat', 'empty', 'not_signed_in', 'provider_unhandled'], true);
            Database::pdo()->prepare(
                'UPDATE base_messages_outbox SET STATUS = ?, ERROR = ?, UPDATED_AT = ? WHERE ID = ?'
            )->execute([
                $failed ? self::FAILED : self::UNKNOWN,
                $error,
                time(),
                (int)$row['ID'],
            ]);
            return;
        }
        $msgId = (string)$payload['provider_msg_id'];
        self::reconcile((int)$row['USER_ID'], (string)$row['OP_ID'], $msgId);
        MessagesIngest::upsertMessage($account, $chat, [
            'ext_id' => $msgId,
            'direction' => 'out',
            'text' => (string)$row['TEXT'],
            'sent_at' => time(),
            'reply_to' => (string)$row['REPLY_TO'],
            'client_cid' => (string)$row['OP_ID'],
            'sender_name' => (string)$account['TITLE'],
        ], false);
    }
}
