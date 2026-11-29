<?php
declare(strict_types=1);

/** Deduplicate Telegram/Max webhook updates by update_id. */
final class BotWebhookUpdatesRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_bot_webhook_updates');
    }

    /**
     * Stable dedup key for a Max update. Max updates carry no update_id, so a redelivery after a slow
     * handler (e.g. a large video download) would run twice. Key = hash of the new message's mid.
     * 0 = not dedupable.
     *
     * @param array<string,mixed> $update
     */
    public static function maxUpdateKey(array $update): int
    {
        $type = (string)($update['update_type'] ?? $update['type'] ?? '');
        if ($type !== 'message_created') {
            return 0;
        }
        $msg = is_array($update['message'] ?? null) ? $update['message']
            : (is_array($update['payload'] ?? null) ? $update['payload'] : []);
        $mid = trim((string)($msg['body']['mid'] ?? $msg['mid'] ?? ''));
        if ($mid === '') {
            return 0;
        }

        return max(1, (int)hexdec(substr(sha1('max:message_created:' . $mid), 0, 15)));
    }

    /** @return bool true if this update should be processed (first seen) */
    public static function claim(string $platform, string $channel, int $updateId): bool
    {
        if ($updateId < 1 || !self::tableReady()) {
            // No table yet — process (migrate pending); still better than dropping traffic.
            return true;
        }
        $platform = strtolower(trim($platform));
        $channel = strtolower(trim($channel));
        try {
            Database::pdo()->prepare(
                'INSERT INTO base_bot_webhook_updates (platform, channel, update_id, seen_at)
                 VALUES (?, ?, ?, ?)'
            )->execute([$platform, $channel, $updateId, time()]);

            return true;
        } catch (Throwable $e) {
            // Duplicate primary key → already processed.
            return false;
        }
    }

    /** Drop rows older than $ttlSeconds (best-effort hygiene). */
    public static function prune(int $ttlSeconds = 604800): void
    {
        if (!self::tableReady()) {
            return;
        }
        $cut = time() - max(3600, $ttlSeconds);
        Database::pdo()->prepare('DELETE FROM base_bot_webhook_updates WHERE seen_at < ?')
            ->execute([$cut]);
    }
}
