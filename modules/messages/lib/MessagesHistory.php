<?php
declare(strict_types=1);

/** Loads an earlier page of one owned dialog from the channel client. */
final class MessagesHistory
{
    public const TYPE = 'messages.history';
    public const TYPE_PHOTOS = 'messages.photos';
    private const PHOTO_BATCH = 3;

    /**
     * @return array{ok:bool,added:int,error:string}
     */
    public static function load(int $userId, int $chatId): array
    {
        $chat = MessagesOwner::requireOwned(MessagesRepository::chat($userId, $chatId));
        if (!MessagesPolicy::chatOpen($chat)) {
            throw new RuntimeException(t('messages.err.disconnected'));
        }
        $account = MessagesRepository::account($userId, (int)$chat['ACCOUNT_ID']);
        if ($account === null) {
            throw new RuntimeException(t('messages.err.account'));
        }
        $oldest = MessagesRepository::oldestMessage($userId, $chatId);
        $fromMs = is_array($oldest) ? ((int)$oldest['SENT_AT'] * 1000) : (int)(microtime(true) * 1000);
        $payload = EventBus::emit('messages.provider.history', [
            'provider' => (string)$account['PROVIDER'],
            'account' => $account,
            'chat' => $chat,
            'from_ms' => $fromMs,
            'limit' => 30,
            'handled' => false,
            'ok' => false,
            'added' => 0,
            'error' => '',
        ]);
        if (empty($payload['handled']) || empty($payload['ok'])) {
            return ['ok' => false, 'added' => 0, 'error' => t('messages.err.history')];
        }
        return ['ok' => true, 'added' => (int)($payload['added'] ?? 0), 'error' => ''];
    }

    public static function refreshNames(int $userId, int $chatId, bool $force = false): void
    {
        $chat = MessagesRepository::chat($userId, $chatId);
        if ($chat === null || !MessagesPolicy::chatOpen($chat)) {
            return;
        }
        if (!in_array((string)$chat['KIND'], ['group', 'channel', 'bot'], true)) {
            return;
        }
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM base_messages_items
             WHERE USER_ID = ? AND CHAT_ID = ? AND DIRECTION = ? AND SENDER_NAME = ? AND SENDER_EXT <> ?
             LIMIT 1'
        );
        $st->execute([$userId, $chatId, 'in', '', '']);
        if ($st->fetchColumn() === false && !$force) {
            return;
        }
        if (!$force) {
            $key = 'messages_names_' . $chatId;
            $last = (int)($_SESSION[$key] ?? 0);
            if ($last > time() - 600) {
                return;
            }
            $_SESSION[$key] = time();
        }
        $account = MessagesRepository::account($userId, (int)$chat['ACCOUNT_ID']);
        if ($account === null) {
            return;
        }
        EventBus::emit('messages.provider.names', [
            'provider' => (string)$account['PROVIDER'],
            'account' => $account,
            'chat' => $chat,
            'handled' => false,
            'ok' => false,
            'updated' => 0,
            'error' => '',
        ]);
    }

    /**
     * @param array{skip_photos?:bool,photo_offset?:int,photo_limit?:int} $opts
     * @return array{ok:bool,photo_total:int,photo_taken:int}
     */
    public static function refreshPhotos(int $userId, int $chatId, array $opts = []): array
    {
        $chat = MessagesRepository::chat($userId, $chatId);
        if ($chat === null || !MessagesPolicy::chatOpen($chat)) {
            return ['ok' => false, 'photo_total' => 0, 'photo_taken' => 0];
        }
        $account = MessagesRepository::account($userId, (int)$chat['ACCOUNT_ID']);
        if ($account === null) {
            return ['ok' => false, 'photo_total' => 0, 'photo_taken' => 0];
        }
        $payload = EventBus::emit('messages.provider.photos', [
            'provider' => (string)$account['PROVIDER'],
            'account' => $account,
            'chat' => $chat,
            'skip_photos' => !empty($opts['skip_photos']),
            'photo_offset' => max(0, (int)($opts['photo_offset'] ?? 0)),
            'photo_limit' => max(0, (int)($opts['photo_limit'] ?? 16)),
            'handled' => false,
            'ok' => false,
            'photo_total' => 0,
            'photo_taken' => 0,
            'error' => '',
        ]);
        return [
            'ok' => !empty($payload['ok']),
            'photo_total' => (int)($payload['photo_total'] ?? 0),
            'photo_taken' => (int)($payload['photo_taken'] ?? 0),
        ];
    }

    public static function needsRefresh(int $userId, int $chatId): bool
    {
        $chat = MessagesRepository::chat($userId, $chatId);
        if ($chat === null || !MessagesPolicy::chatOpen($chat)) {
            return false;
        }
        if (!Database::columnExists('base_messages_chats', 'PHOTOS_AT')) {
            return true;
        }
        return (int)($chat['PHOTOS_AT'] ?? 0) < time() - 600;
    }

    public static function markFilled(int $userId, int $chatId): void
    {
        if (!Database::columnExists('base_messages_chats', 'PHOTOS_AT')) {
            return;
        }
        Database::pdo()->prepare(
            'UPDATE base_messages_chats SET PHOTOS_AT = ? WHERE ID = ? AND USER_ID = ?'
        )->execute([time(), $chatId, $userId]);
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onStart(array $job, array $opts): array
    {
        $userId = MessagesOwner::userId();
        $chatId = (int)($job['chat_id'] ?? 0);
        MessagesOwner::requireOwned(MessagesRepository::chat($userId, $chatId));
        $job = MessagesOwner::stampJob($job);
        $job['chat_id'] = $chatId;
        $job['progress'] = 0;
        $job['progress_overall'] = 0;
        $job['message'] = t('messages.longjob.history_start');
        LongJob::appendLog($job, t('messages.longjob.history_start'));
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function tick(array $job): array
    {
        $userId = MessagesOwner::jobUserId($job);
        $chatId = (int)($job['chat_id'] ?? 0);
        $result = self::load($userId, $chatId);
        if (!$result['ok']) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = $result['error'];
            $job['message'] = $result['error'];
            LongJob::appendLog($job, $result['error']);
            return $job;
        }
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['result'] = ['chat_id' => $chatId, 'added' => $result['added']];
        $job['message'] = t('messages.longjob.history_done', ['n' => (string)$result['added']]);
        LongJob::appendLog($job, (string)$job['message']);
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @param array<string,mixed> $opts
     * @return array<string,mixed>
     */
    public static function onPhotosStart(array $job, array $opts): array
    {
        $userId = MessagesOwner::userId();
        $chatId = (int)($job['chat_id'] ?? 0);
        MessagesOwner::requireOwned(MessagesRepository::chat($userId, $chatId));
        $job = MessagesOwner::stampJob($job);
        $job['chat_id'] = $chatId;
        $job['phase'] = 'labels';
        $job['photo_offset'] = 0;
        $job['progress'] = 0;
        $job['progress_overall'] = 0;
        $job['message'] = t('messages.longjob.photos_start');
        LongJob::appendLog($job, t('messages.longjob.photos_start'));
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    public static function photosTick(array $job): array
    {
        $userId = MessagesOwner::jobUserId($job);
        $chatId = (int)($job['chat_id'] ?? 0);
        MessagesOwner::requireOwned(MessagesRepository::chat($userId, $chatId));
        $phase = (string)($job['phase'] ?? 'labels');
        if ($phase === 'labels') {
            self::refreshNames($userId, $chatId, true);
            $filled = self::refreshPhotos($userId, $chatId, ['skip_photos' => true, 'photo_limit' => 0]);
            if (!$filled['ok']) {
                $job['status'] = LongJob::STATUS_ERROR;
                $job['error'] = t('messages.err.photos');
                $job['message'] = t('messages.err.photos');
                LongJob::appendLog($job, t('messages.err.photos'));
                return $job;
            }
            $job['phase'] = 'photos';
            $job['photo_offset'] = 0;
            $job['photo_total'] = $filled['photo_total'];
            $job['status'] = LongJob::STATUS_RUNNING;
            $job['progress'] = 20;
            $job['progress_overall'] = 20;
            $job['message'] = t('messages.longjob.photos_load');
            LongJob::appendLog($job, t('messages.longjob.photos_load'));
            return $job;
        }
        $offset = max(0, (int)($job['photo_offset'] ?? 0));
        $filled = self::refreshPhotos($userId, $chatId, [
            'photo_offset' => $offset,
            'photo_limit' => self::PHOTO_BATCH,
        ]);
        if (!$filled['ok']) {
            $job['status'] = LongJob::STATUS_ERROR;
            $job['error'] = t('messages.err.photos');
            $job['message'] = t('messages.err.photos');
            LongJob::appendLog($job, t('messages.err.photos'));
            return $job;
        }
        $taken = $filled['photo_taken'];
        $total = max((int)($job['photo_total'] ?? 0), $filled['photo_total']);
        $next = $offset + max($taken, self::PHOTO_BATCH);
        $job['photo_offset'] = $next;
        $job['photo_total'] = $total;
        $progress = $total > 0 ? min(95, 20 + (int)floor(75 * min($next, $total) / $total)) : 90;
        $job['progress'] = $progress;
        $job['progress_overall'] = $progress;
        $job['message'] = t('messages.longjob.photos_load');
        if ($total < 1 || $taken < 1 || $next >= $total) {
            return self::photosDone($job, $userId, $chatId);
        }
        $job['status'] = LongJob::STATUS_RUNNING;
        return $job;
    }

    /**
     * @param array<string,mixed> $job
     * @return array<string,mixed>
     */
    private static function photosDone(array $job, int $userId, int $chatId): array
    {
        self::markFilled($userId, $chatId);
        $job['status'] = LongJob::STATUS_DONE;
        $job['progress'] = 100;
        $job['progress_overall'] = 100;
        $job['result'] = ['chat_id' => $chatId];
        $job['message'] = t('messages.longjob.photos_done');
        LongJob::appendLog($job, t('messages.longjob.photos_done'));
        return $job;
    }
}
