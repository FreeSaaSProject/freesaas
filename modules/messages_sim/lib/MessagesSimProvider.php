<?php
declare(strict_types=1);

/** Second in-process test channel. Same person names as the MAX simulator, different account. */
final class MessagesSimProvider
{
    public static function register(): void
    {
        MessagesProviders::register('sim', [
            'module' => 'messages_sim',
            'label_key' => 'messages_sim.module.name',
            'delivery' => 'api',
            'capabilities' => ['history', 'send', 'reply', 'react', 'search', 'open'],
        ]);
    }

    /** @param mixed $payload @return mixed */
    public static function onSeed($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'sim') {
            return $payload;
        }
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : null;
        if ($account === null) {
            return $payload;
        }
        self::syncAccount($account);
        $payload['handled'] = true;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onSync($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $userId = (int)($payload['user_id'] ?? 0);
        foreach (MessagesRepository::accounts($userId) as $account) {
            if ((string)$account['PROVIDER'] === 'sim') {
                self::syncAccount($account);
                $payload['handled'] = true;
            }
        }
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onFind($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'sim') {
            return $payload;
        }
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        $query = mb_strtolower(trim((string)($payload['query'] ?? '')), 'UTF-8');
        $digits = preg_replace('/\D+/', '', (string)($payload['query'] ?? '')) ?? '';
        $people = [];
        $userId = (int)($account['USER_ID'] ?? 0);
        $accountId = (int)($account['ID'] ?? 0);
        foreach (MessagesRepository::chats($userId, ['account_id' => $accountId]) as $chat) {
            if (!in_array((string)$chat['KIND'], ['direct', 'group', 'channel'], true)) {
                continue;
            }
            $title = mb_strtolower((string)$chat['TITLE'], 'UTF-8');
            if ($query !== '' && !str_contains($title, $query)) {
                continue;
            }
            $people[] = [
                'peer_ext' => self::peerOf($userId, (int)$chat['ID'], (string)$chat['EXT_ID']),
                'name' => (string)$chat['TITLE'],
                'phone' => '',
                'chat_ext' => (string)$chat['EXT_ID'],
                'kind' => (string)$chat['KIND'],
            ];
        }
        $hidden = ['peer_ext' => 'nina', 'name' => 'Нина', 'phone' => '+70001112233', 'chat_ext' => 'sim-nina'];
        $hiddenName = mb_strtolower($hidden['name'], 'UTF-8');
        $hiddenDigits = preg_replace('/\D+/', '', $hidden['phone']) ?? '';
        if ($query === '' || str_contains($hiddenName, $query) || ($digits !== '' && str_contains($hiddenDigits, $digits))) {
            $people[] = $hidden;
        }
        $payload['handled'] = true;
        $payload['ok'] = true;
        $payload['people'] = $people;
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onOpen($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'sim') {
            return $payload;
        }
        $peer = trim((string)($payload['peer_ext'] ?? ''));
        $payload['handled'] = true;
        $payload['ok'] = false;
        if ($peer === 'nina') {
            $payload['ok'] = true;
            $payload['chat_ext'] = 'sim-nina';
            $payload['title'] = 'Нина';
            $payload['messages'] = [];
            return $payload;
        }
        $account = is_array($payload['account'] ?? null) ? $payload['account'] : [];
        foreach (MessagesRepository::chats((int)($account['USER_ID'] ?? 0), ['account_id' => (int)($account['ID'] ?? 0)]) as $chat) {
            if (self::peerOf((int)$chat['USER_ID'], (int)$chat['ID'], (string)$chat['EXT_ID']) === $peer) {
                $payload['ok'] = true;
                $payload['chat_ext'] = (string)$chat['EXT_ID'];
                $payload['title'] = (string)$chat['TITLE'];
                $payload['messages'] = [];
                return $payload;
            }
        }
        $payload['error'] = 'not_found';
        return $payload;
    }

    private static function peerOf(int $userId, int $chatId, string $fallback): string
    {
        $st = Database::pdo()->prepare(
            'SELECT EXT_ID FROM base_messages_participants WHERE CHAT_ID = ? AND USER_ID = ? AND IS_SELF = 0 ORDER BY ID LIMIT 1'
        );
        $st->execute([$chatId, $userId]);
        $peer = trim((string)$st->fetchColumn());
        return $peer !== '' ? $peer : $fallback;
    }

    /** @param mixed $payload @return mixed */
    public static function onSend($payload)
    {
        if (!is_array($payload) || (string)($payload['provider'] ?? '') !== 'sim') {
            return $payload;
        }
        $outbox = is_array($payload['outbox'] ?? null) ? $payload['outbox'] : [];
        $payload['handled'] = true;
        $payload['ok'] = true;
        $payload['provider_msg_id'] = 'sim-' . (string)($outbox['OP_ID'] ?? bin2hex(random_bytes(4)));
        return $payload;
    }

    /** @param mixed $payload @return mixed */
    public static function onReact($payload)
    {
        if (!is_array($payload)) {
            return $payload;
        }
        $chat = is_array($payload['chat'] ?? null) ? $payload['chat'] : [];
        $account = MessagesRepository::account((int)($chat['USER_ID'] ?? 0), (int)($chat['ACCOUNT_ID'] ?? 0));
        if ($account === null || (string)$account['PROVIDER'] !== 'sim') {
            return $payload;
        }
        $messageExt = trim((string)($payload['message_ext'] ?? ''));
        $emoji = trim((string)($payload['emoji'] ?? ''));
        if ($messageExt === '' || $emoji === '') {
            return $payload;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_messages_items WHERE USER_ID = ? AND CHAT_ID = ? AND EXT_ID = ? LIMIT 1'
        );
        $st->execute([(int)$chat['USER_ID'], (int)$chat['ID'], $messageExt]);
        $messageId = (int)$st->fetchColumn();
        if ($messageId > 0) {
            Database::pdo()->prepare(
                'INSERT INTO base_messages_reactions (USER_ID, MESSAGE_ID, ACTOR_EXT, EMOJI, UPDATED_AT)
                 VALUES (?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE UPDATED_AT = VALUES(UPDATED_AT)'
            )->execute([(int)$chat['USER_ID'], $messageId, 'self', mb_substr($emoji, 0, 32, 'UTF-8'), time()]);
        }
        $payload['handled'] = true;
        return $payload;
    }

    /** @param array<string,mixed> $account */
    public static function syncAccount(array $account): void
    {
        $now = time();
        $chats = [
            [
                'ext_id' => 'sim-anna',
                'kind' => 'direct',
                'title' => 'Анна',
                'cursor' => 'done',
                'phase' => 'history',
                'participants' => [
                    ['ext_id' => 'self', 'name' => (string)$account['TITLE'], 'is_self' => 1],
                    ['ext_id' => 'anna', 'name' => 'Анна'],
                ],
                'messages' => [
                    ['ext_id' => 'sim-anna-1', 'sender_ext' => 'anna', 'sender_name' => 'Анна', 'text' => 'Напишу и сюда.', 'sent_at' => $now - 3600, 'direction' => 'in'],
                    ['ext_id' => 'sim-anna-2', 'sender_ext' => 'self', 'sender_name' => (string)$account['TITLE'], 'text' => 'Вижу оба канала.', 'sent_at' => $now - 3500, 'direction' => 'out'],
                ],
            ],
            [
                'ext_id' => 'sim-news',
                'kind' => 'channel',
                'title' => 'Sim news',
                'caps' => ['readonly' => 1, 'send' => 0],
                'participants' => [],
                'messages' => [
                    ['ext_id' => 'sim-news-1', 'sender_name' => 'Sim news', 'text' => 'Read only.', 'sent_at' => $now - 7200, 'direction' => 'in'],
                ],
            ],
        ];
        MessagesIngest::applyChats($account, $chats, true);
    }
}
