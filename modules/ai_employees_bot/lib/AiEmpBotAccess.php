<?php
declare(strict_types=1);

/** Who may manage digital employees from a bot chat. Always re-checked per update, never cached in chat state. */
final class AiEmpBotAccess
{
    public const PERMISSION = 'ai_employees.manage';

    /** Staff user id of the chat (linked identity) or 0. @param array<string,mixed> $ctx */
    public static function userId(array $ctx): int
    {
        $user = is_array($ctx['user'] ?? null) ? $ctx['user'] : null;
        if ($user === null || (string)($ctx['audience'] ?? 'staff') !== 'staff') {
            return 0;
        }
        return (int)($user['id'] ?? 0);
    }

    /** Runs $fn with the user's permissions; returns [allowed, result]. */
    public static function run(int $userId, callable $fn): array
    {
        if ($userId < 1) {
            return [false, null];
        }
        $allowed = false;
        $result = null;
        try {
            Auth::runAs($userId, static function () use (&$allowed, &$result, $fn): void {
                if (!Auth::can(self::PERMISSION)) {
                    return;
                }
                $allowed = true;
                $result = $fn();
            });
        } catch (AiEmpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            // runAs: user not found / disabled.
            return [false, null];
        }
        return [$allowed, $result];
    }

    public static function canManage(int $userId): bool
    {
        return self::run($userId, static function (): bool {
            return true;
        })[0];
    }

    /**
     * Enabled staff users with the manage permission that are linked to a bot chat, optionally limited to $only.
     *
     * @param list<int> $only
     * @return list<int>
     */
    public static function recipients(array $only = []): array
    {
        $ids = $only;
        if ($ids === []) {
            if (!class_exists('BotLinksRepository', false) || !BotLinksRepository::tableReady()) {
                return [];
            }
            $st = Database::pdo()->prepare(
                "SELECT l.ID_ENTITY FROM base_bot_links l JOIN base_users u ON u.id = l.ID_ENTITY
                 WHERE l.BOT_SOURCE = ? AND u.enabled = '1'"
            );
            $st->execute([BotLinksRepository::SOURCE_STAFF]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        }
        $out = [];
        foreach (array_unique($ids) as $id) {
            if ($id > 0 && self::canManage($id)) {
                $out[] = $id;
            }
        }
        return $out;
    }
}
