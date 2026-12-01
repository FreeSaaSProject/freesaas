<?php
declare(strict_types=1);

/**
 * snooze (per user, timed) and hidden (instance-wide, "I am sure") states of advisor items.
 */
final class AdvisorStateRepository
{
    public const SNOOZE_DAYS = 30;
    public const STATE_SNOOZE = 'snooze';
    public const STATE_HIDDEN = 'hidden';

    public static function ready(): bool
    {
        try {
            return Database::tableExists('base_advisor_state');
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function snooze(string $itemId, int $userId, int $days = self::SNOOZE_DAYS): void
    {
        if (!self::ready() || $userId < 1) {
            return;
        }
        $until = time() + max(1, $days) * 86400;
        self::upsert($itemId, self::STATE_SNOOZE, $userId, $until, '', $userId);
    }

    public static function unsnooze(string $itemId, int $userId): void
    {
        if (!self::ready()) {
            return;
        }
        $st = Database::pdo()->prepare(
            'DELETE FROM base_advisor_state WHERE ITEM_ID = ? AND STATE = ? AND ID_USER = ?'
        );
        $st->execute([$itemId, self::STATE_SNOOZE, $userId]);
    }

    public static function hide(string $itemId, int $byUserId, string $note = ''): void
    {
        if (!self::ready()) {
            return;
        }
        self::upsert($itemId, self::STATE_HIDDEN, 0, 0, mb_substr(trim($note), 0, 255), $byUserId);
    }

    public static function unhide(string $itemId): void
    {
        if (!self::ready()) {
            return;
        }
        $st = Database::pdo()->prepare('DELETE FROM base_advisor_state WHERE ITEM_ID = ? AND STATE = ?');
        $st->execute([$itemId, self::STATE_HIDDEN]);
    }

    /** @return array<string,array{note:string,created_by:int,created_at:int,by_name:string}> */
    public static function hiddenMap(): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ITEM_ID, NOTE, CREATED_BY, CREATED_AT FROM base_advisor_state WHERE STATE = ?'
        );
        $st->execute([self::STATE_HIDDEN]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $by = (int)$row['CREATED_BY'];
            $out[(string)$row['ITEM_ID']] = [
                'note' => (string)$row['NOTE'],
                'created_by' => $by,
                'created_at' => (int)$row['CREATED_AT'],
                'by_name' => self::userName($by),
            ];
        }
        return $out;
    }

    /** @return array<string,int> itemId => until_ts (active only) */
    public static function snoozeMap(int $userId): array
    {
        if (!self::ready() || $userId < 1) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ITEM_ID, UNTIL_TS FROM base_advisor_state WHERE STATE = ? AND ID_USER = ? AND UNTIL_TS > ?'
        );
        $st->execute([self::STATE_SNOOZE, $userId, time()]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string)$row['ITEM_ID']] = (int)$row['UNTIL_TS'];
        }
        return $out;
    }

    public static function purgeExpired(): void
    {
        if (!self::ready()) {
            return;
        }
        $st = Database::pdo()->prepare('DELETE FROM base_advisor_state WHERE STATE = ? AND UNTIL_TS <= ?');
        $st->execute([self::STATE_SNOOZE, time()]);
    }

    private static function upsert(string $itemId, string $state, int $userId, int $until, string $note, int $by): void
    {
        $st = Database::pdo()->prepare(
            'INSERT INTO base_advisor_state (ITEM_ID, STATE, ID_USER, UNTIL_TS, NOTE, CREATED_BY, CREATED_AT)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE UNTIL_TS = VALUES(UNTIL_TS), NOTE = VALUES(NOTE),
               CREATED_BY = VALUES(CREATED_BY), CREATED_AT = VALUES(CREATED_AT)'
        );
        $st->execute([$itemId, $state, $userId, $until, $note, $by, time()]);
    }

    private static function userName(int $userId): string
    {
        if ($userId < 1) {
            return '';
        }
        try {
            return UsersRepository::nameById($userId);
        } catch (Throwable $e) {
            return '';
        }
    }
}
