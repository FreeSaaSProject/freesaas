<?php
declare(strict_types=1);

/**
 * Staff <-> branch access mapping (base_staff_branches).
 */
final class StaffBranchesRepository
{
    /** @var array<int,list<int>> */
    private static $userBranchesCache = [];

    /** @var array<int,int> */
    private static $userDefaultCache = [];

    public static function tableReady(): bool
    {
        return Database::tableExists('base_staff_branches');
    }

    public static function clearCache(): void
    {
        self::$userBranchesCache = [];
        self::$userDefaultCache = [];
    }

    /**
     * Allowed branch IDs explicitly assigned to $userId.
     *
     * @return list<int>
     */
    public static function branchIdsForUser(int $userId): array
    {
        if ($userId < 1 || !self::tableReady()) {
            return [];
        }
        if (isset(self::$userBranchesCache[$userId])) {
            return self::$userBranchesCache[$userId];
        }
        $st = Database::pdo()->prepare(
            'SELECT BRANCH_ID, IS_DEFAULT FROM base_staff_branches WHERE USER_ID = ? ORDER BY IS_DEFAULT DESC, BRANCH_ID ASC'
        );
        $st->execute([$userId]);
        $ids = [];
        $def = 0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $bid = (int)($r['BRANCH_ID'] ?? 0);
            if ($bid > 0) {
                $ids[] = $bid;
                if ($def === 0 && !empty($r['IS_DEFAULT'])) {
                    $def = $bid;
                }
            }
        }
        self::$userDefaultCache[$userId] = $def > 0 ? $def : ($ids[0] ?? 0);
        return self::$userBranchesCache[$userId] = array_values(array_unique($ids));
    }

    public static function defaultBranchIdForUser(int $userId): int
    {
        self::branchIdsForUser($userId);
        return self::$userDefaultCache[$userId] ?? 0;
    }

    /**
     * Replace user's branch assignments.
     *
     * @param list<int> $branchIds
     */
    public static function saveForUser(int $userId, array $branchIds, int $defaultBranchId = 0): void
    {
        if ($userId < 1 || !self::tableReady()) {
            return;
        }
        $valid = BranchesRepository::names(false);
        $clean = [];
        foreach ($branchIds as $raw) {
            $bid = (int)$raw;
            if ($bid > 0 && isset($valid[$bid])) {
                $clean[$bid] = $bid;
            }
        }
        $list = array_values($clean);
        if ($defaultBranchId > 0 && !isset($clean[$defaultBranchId])) {
            $defaultBranchId = $list[0] ?? 0;
        } elseif ($defaultBranchId < 1 && $list !== []) {
            $defaultBranchId = $list[0];
        }

        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_staff_branches WHERE USER_ID = ?')->execute([$userId]);
        if ($list !== []) {
            $ins = $pdo->prepare(
                'INSERT INTO base_staff_branches (USER_ID, BRANCH_ID, IS_DEFAULT) VALUES (?, ?, ?)'
            );
            foreach ($list as $bid) {
                $ins->execute([$userId, $bid, $bid === $defaultBranchId ? 1 : 0]);
            }
        }
        self::clearCache();
    }
}
