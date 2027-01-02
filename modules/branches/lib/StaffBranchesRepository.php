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
     * @param list<int> $userIds
     * @return array<int,list<int>> user id => branch ids
     */
    public static function mapForUsers(array $userIds): array
    {
        $want = [];
        foreach ($userIds as $raw) {
            $id = (int)$raw;
            if ($id > 0) {
                $want[$id] = $id;
            }
        }
        if ($want === [] || !self::tableReady()) {
            return [];
        }
        $missing = [];
        $out = [];
        foreach ($want as $id) {
            if (isset(self::$userBranchesCache[$id])) {
                $out[$id] = self::$userBranchesCache[$id];
            } else {
                $missing[] = $id;
                $out[$id] = [];
            }
        }
        if ($missing === []) {
            return $out;
        }
        $in = implode(',', $missing);
        $rows = Database::pdo()->query(
            "SELECT USER_ID, BRANCH_ID, IS_DEFAULT FROM base_staff_branches
             WHERE USER_ID IN ({$in})
             ORDER BY IS_DEFAULT DESC, BRANCH_ID ASC"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $defs = [];
        foreach ($rows as $r) {
            $uid = (int)($r['USER_ID'] ?? 0);
            $bid = (int)($r['BRANCH_ID'] ?? 0);
            if ($uid < 1 || $bid < 1) {
                continue;
            }
            $out[$uid][] = $bid;
            if (!isset($defs[$uid]) && !empty($r['IS_DEFAULT'])) {
                $defs[$uid] = $bid;
            }
        }
        foreach ($missing as $uid) {
            $ids = array_values(array_unique($out[$uid] ?? []));
            $out[$uid] = $ids;
            self::$userBranchesCache[$uid] = $ids;
            self::$userDefaultCache[$uid] = $defs[$uid] ?? ($ids[0] ?? 0);
        }
        return $out;
    }

    /**
     * @return list<int>
     */
    public static function userIdsForBranch(int $branchId): array
    {
        if ($branchId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT DISTINCT USER_ID FROM base_staff_branches WHERE BRANCH_ID = ? AND USER_ID > 0'
        );
        $st->execute([$branchId]);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $raw) {
            $id = (int)$raw;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Staff with no explicit branch assignment.
     *
     * @return list<int>
     */
    public static function unassignedUserIds(): array
    {
        if (!self::tableReady() || !Database::tableExists('base_users')) {
            return [];
        }
        $rows = Database::pdo()->query(
            'SELECT u.id FROM base_users u
             LEFT JOIN base_staff_branches sb ON sb.USER_ID = u.id
             WHERE sb.USER_ID IS NULL'
        )->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $ids = [];
        foreach ($rows as $raw) {
            $id = (int)$raw;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return $ids;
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
