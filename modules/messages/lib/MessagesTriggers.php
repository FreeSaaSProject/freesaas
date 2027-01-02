<?php
declare(strict_types=1);

/**
 * Owner triggers that wake a bound digital employee on a live inbound message.
 * The mailbox must already be published. Message text in the event is conversation data.
 */
final class MessagesTriggers
{
    public const PREF_ON = 'messages.triggers';
    public const PREF_EMPLOYEE = 'messages.trigger_employee';
    public const DEBOUNCE = 120;

    public static function employeesReady(): bool
    {
        return class_exists('ModuleManager', false) && ModuleManager::isEnabled('ai_employees');
    }

    public static function on(int $ownerId): bool
    {
        if ($ownerId < 1 || !class_exists('UserPrefsRepository', false)) {
            return false;
        }
        return UserPrefsRepository::get($ownerId, self::PREF_ON) === '1';
    }

    public static function employeeId(int $ownerId): int
    {
        if ($ownerId < 1 || !class_exists('UserPrefsRepository', false)) {
            return 0;
        }
        return (int)(UserPrefsRepository::get($ownerId, self::PREF_EMPLOYEE) ?? 0);
    }

    /**
     * @return list<array{id:int,label:string,user_id:int}>
     */
    public static function employeeOptions(): array
    {
        if (!self::employeesReady() || !class_exists('EventBus', false)) {
            return [];
        }
        $payload = EventBus::emit('messages.employee_options', ['options' => []]);
        $list = is_array($payload['options'] ?? null) ? $payload['options'] : [];
        $out = [];
        foreach ($list as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int)($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $label = trim((string)($row['label'] ?? ''));
            $out[] = [
                'id' => $id,
                'label' => $label !== '' ? $label : ('#' . $id),
                'user_id' => (int)($row['user_id'] ?? 0),
            ];
        }
        return $out;
    }

    public static function save(int $ownerId, bool $on, int $employeeId): void
    {
        if ($ownerId !== MessagesOwner::actorId()) {
            throw new RuntimeException(t('messages.err.forbidden'));
        }
        if (!class_exists('UserPrefsRepository', false)) {
            throw new RuntimeException(t('messages.err.forbidden'));
        }
        if (!$on) {
            UserPrefsRepository::set($ownerId, self::PREF_ON, '0');
            return;
        }
        if (!self::employeesReady()) {
            throw new RuntimeException(t('messages.err.triggers_employees'));
        }
        if (!MessagesOwner::isShared($ownerId)) {
            throw new RuntimeException(t('messages.err.triggers_share'));
        }
        $staffId = self::staffUserId($employeeId);
        if ($employeeId < 1 || $staffId < 1) {
            throw new RuntimeException(t('messages.err.triggers_employee'));
        }
        UserPrefsRepository::set($ownerId, self::PREF_EMPLOYEE, (string)$employeeId);
        UserPrefsRepository::set($ownerId, self::PREF_ON, '1');
        MessagesOwner::setWorkMailbox($staffId, $ownerId);
    }

    public static function ready(int $ownerId): bool
    {
        return $ownerId > 0
            && self::employeesReady()
            && self::on($ownerId)
            && self::employeeId($ownerId) > 0
            && MessagesOwner::isShared($ownerId);
    }

    /**
     * @param array<int,array<string,mixed>> $pending
     * @param array<string,mixed> $account
     * @param array<string,mixed> $chat
     * @param array<string,mixed> $message
     */
    public static function noteLive(array &$pending, array $account, array $chat, array $message): void
    {
        $direction = ((string)($message['direction'] ?? '')) === 'out' || !empty($message['outgoing']) ? 'out' : 'in';
        if ($direction !== 'in' || !empty($message['deleted'])) {
            return;
        }
        $chatId = (int)($chat['ID'] ?? 0);
        if ($chatId < 1) {
            return;
        }
        $text = trim(MessagesIngest::plainText(MessagesIngest::storedText($message)));
        if ($text === '' && is_array($message['attachments'] ?? null) && $message['attachments'] !== []) {
            $text = (string)($message['attachments'][0]['name'] ?? '');
        }
        $row = $pending[$chatId] ?? [
            'chat_id' => $chatId,
            'kind' => (string)($chat['KIND'] ?? 'direct'),
            'title' => (string)($chat['TITLE'] ?? ''),
            'provider' => (string)($account['PROVIDER'] ?? ''),
            'sender' => '',
            'preview' => '',
            'count' => 0,
            'can_reply' => empty(MessagesIngest::chatCaps($chat)['readonly']),
        ];
        $row['count'] = (int)$row['count'] + 1;
        $sender = trim((string)($message['sender_name'] ?? ''));
        if ($sender !== '') {
            $row['sender'] = $sender;
        }
        $row['preview'] = mb_substr($text, 0, 500, 'UTF-8');
        $pending[$chatId] = $row;
    }

    /**
     * @param array<int,array<string,mixed>> $pending
     */
    public static function flush(int $ownerId, array $pending): void
    {
        if ($pending === [] || !self::ready($ownerId) || !class_exists('EventBus', false)) {
            return;
        }
        $employeeId = self::employeeId($ownerId);
        foreach ($pending as $row) {
            $chatId = (int)($row['chat_id'] ?? 0);
            if ($chatId < 1 || self::recent($ownerId, $chatId)) {
                continue;
            }
            $payload = [
                'owner_id' => $ownerId,
                'employee_id' => $employeeId,
                'chat_id' => $chatId,
                'provider' => (string)($row['provider'] ?? ''),
                'kind' => (string)($row['kind'] ?? 'direct'),
                'title' => (string)($row['title'] ?? ''),
                'sender' => (string)($row['sender'] ?? ''),
                'preview' => (string)($row['preview'] ?? ''),
                'count' => (int)($row['count'] ?? 1),
                'can_reply' => !empty($row['can_reply']),
                'url' => '/messages/chat/' . $chatId . '?owner_id=' . $ownerId,
            ];
            try {
                EventBus::emit('messages.message.received', $payload);
                self::mark($ownerId, $chatId);
            } catch (Throwable $e) {
                error_log('[messages] trigger wake: ' . $e->getMessage());
            }
        }
    }

    private static function staffUserId(int $employeeId): int
    {
        foreach (self::employeeOptions() as $opt) {
            if ((int)$opt['id'] === $employeeId) {
                return (int)$opt['user_id'];
            }
        }
        return 0;
    }

    private static function recent(int $ownerId, int $chatId): bool
    {
        if (!Database::tableExists('base_messages_wakes')) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'SELECT LAST_AT FROM base_messages_wakes WHERE USER_ID = ? AND CHAT_ID = ? LIMIT 1'
        );
        $st->execute([$ownerId, $chatId]);
        $at = (int)$st->fetchColumn();
        return $at > 0 && (time() - $at) < self::DEBOUNCE;
    }

    private static function mark(int $ownerId, int $chatId): void
    {
        if (!Database::tableExists('base_messages_wakes')) {
            return;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_messages_wakes (USER_ID, CHAT_ID, LAST_AT) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE LAST_AT = VALUES(LAST_AT)'
        )->execute([$ownerId, $chatId, time()]);
    }
}
