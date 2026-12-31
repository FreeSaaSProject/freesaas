<?php
declare(strict_types=1);

/**
 * RM-20 fragment: per-account staff ACL.
 * Empty ACL for an account = SUPERADMIN_ACCESS only.
 * Staff need ledger.* permission (route gate) and an explicit ACL row on the account.
 */
final class LedgerAccountAcl
{
    /** Nesting depth for system auto-postings (payments auto-DPS, bank sync, acquiring). */
    private static int $systemDepth = 0;

    /**
     * Run a system auto-posting without per-user account ACL (period lock still applies).
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function runSystem(callable $fn)
    {
        self::$systemDepth++;
        try {
            return $fn();
        } finally {
            self::$systemDepth--;
        }
    }

    public static function tableReady(): bool
    {
        return Database::tableExists('base_account_user_acl');
    }

    /** @return list<int> */
    public static function userIdsForAccount(int $accountId): array
    {
        if ($accountId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID_USER FROM base_account_user_acl WHERE ID_ACCOUNT = ? ORDER BY ID_USER ASC'
        );
        $st->execute([$accountId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uid) {
            $id = (int)$uid;
            if ($id > 0) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /** True when at least one staff ACL row exists (not “open”). */
    public static function isRestricted(int $accountId): bool
    {
        return self::userIdsForAccount($accountId) !== [];
    }

    public static function canAccess(int $accountId, ?int $userId = null): bool
    {
        if ($accountId < 1) {
            return false;
        }
        // Session-level bypasses apply only when checking the current actor (no explicit userId).
        if ($userId === null) {
            if (self::$systemDepth > 0 || Auth::capability('SUPERADMIN_ACCESS')) {
                return true;
            }
            // No logged-in staff session (CLI / cron / webhook / AgentAuth): not a restricted staff user.
            if (Auth::userId() < 1) {
                return true;
            }
        }
        if (!self::tableReady()) {
            return false;
        }
        $uid = $userId !== null ? $userId : Auth::userId();
        if ($uid < 1) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM base_account_user_acl WHERE ID_ACCOUNT = ? AND ID_USER = ? LIMIT 1'
        );
        $st->execute([$accountId, $uid]);
        return (bool)$st->fetchColumn();
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertCanView(int $accountId): void
    {
        if (!self::canAccess($accountId)) {
            throw new InvalidArgumentException(t('ledger.acl.err.forbidden'));
        }
    }

    /**
     * @throws InvalidArgumentException
     */
    public static function assertCanWrite(int $accountId): void
    {
        self::assertCanView($accountId);
    }

    /**
     * Filter account ids the current user may see.
     *
     * @param list<int> $accountIds
     * @return list<int>
     */
    public static function filterAccountIds(array $accountIds): array
    {
        $out = [];
        foreach ($accountIds as $id) {
            $id = (int)$id;
            if ($id > 0 && self::canAccess($id)) {
                $out[] = $id;
            }
        }
        return $out;
    }

    /**
     * Account IDs the current user may see.
     * null = no filter (superadmin). Empty list = none.
     *
     * @return list<int>|null
     */
    public static function allowedAccountIds(?int $userId = null): ?array
    {
        if ($userId === null) {
            if (self::$systemDepth > 0 || Auth::capability('SUPERADMIN_ACCESS') || Auth::userId() < 1) {
                return null;
            }
        }
        if (!self::tableReady()) {
            return [];
        }
        $uid = $userId !== null ? $userId : Auth::userId();
        if ($uid < 1) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT ID_ACCOUNT FROM base_account_user_acl WHERE ID_USER = ? ORDER BY ID_ACCOUNT ASC'
        );
        $st->execute([$uid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $aid) {
            $aid = (int)$aid;
            if ($aid > 0) {
                $out[] = $aid;
            }
        }
        return $out;
    }

    /**
     * SQL fragment limiting a column to accounts the current user may see.
     * null = no filter (superadmin / system). Empty allowed list → `0=1`.
     *
     * @return array{sql:string,params:list<int>}|null
     */
    public static function sqlFilter(string $column): ?array
    {
        $allowed = self::allowedAccountIds();
        if ($allowed === null) {
            return null;
        }
        if ($allowed === []) {
            return ['sql' => '0=1', 'params' => []];
        }
        $col = preg_replace('/[^a-zA-Z0-9_.]/', '', $column) ?: 'ID_ACCOUNT';
        $ph = implode(',', array_fill(0, count($allowed), '?'));
        return ['sql' => $col . ' IN (' . $ph . ')', 'params' => $allowed];
    }

    /**
     * Staff eligible for account ACL checkboxes: enabled, not IS_HIDDEN, not SUPERADMIN,
     * and personal permissions include ledger.view or ledger.edit.
     * If a row is listed here, granting ACL means they can open ledger and use the account.
     *
     * @return list<array{id:int,login:string,name:string,status_id:int,status_name:string}>
     */
    public static function listEligibleStaff(): array
    {
        if (!class_exists('UsersRepository', false) || !Database::tableExists('base_users')) {
            return [];
        }
        $cols = ['u.id', 'u.login', 'u.name', 'u.status'];
        $hasStatus = Database::columnExists('base_users', 'ID_STATUS');
        $hasStatus2 = Database::columnExists('base_users', 'ID_STATUS2');
        $hasHidden = Database::columnExists('base_users', 'IS_HIDDEN');
        $hasSuperCol = Database::tableExists('base_admin_statuses')
            && Database::columnExists('base_admin_statuses', 'SUPERADMIN_ACCESS');
        if ($hasStatus) {
            $cols[] = 'u.ID_STATUS';
        }
        if ($hasStatus2) {
            $cols[] = 'u.ID_STATUS2';
        }
        if ($hasHidden) {
            $cols[] = 'COALESCE(u.IS_HIDDEN, 0) AS is_hidden';
        }
        $sql = 'SELECT ' . implode(', ', $cols) . ' FROM base_users u WHERE u.enabled = \'1\'';
        if ($hasHidden) {
            $sql .= ' AND COALESCE(u.IS_HIDDEN, 0) = 0';
        }
        $sql .= ' ORDER BY u.name ASC, u.login ASC LIMIT 500';
        $rows = Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $names = UsersRepository::statusNames();
        $out = [];
        foreach ($rows as $r) {
            $id = (int)($r['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $statusId = (int)($r['ID_STATUS'] ?? 0);
            $status2Id = (int)($r['ID_STATUS2'] ?? 0);
            if ($hasSuperCol) {
                if (UsersRepository::statusIsSuperadmin($statusId)
                    || ($status2Id > 0 && UsersRepository::statusIsSuperadmin($status2Id))
                ) {
                    continue;
                }
            }
            $perms = UsersRepository::decodePermissions($r['status'] ?? null);
            $hasLedger = !empty($perms['ledger.view']) || !empty($perms['ledger.edit']);
            if (!$hasLedger) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'login' => (string)($r['login'] ?? ''),
                'name' => (string)($r['name'] ?? ''),
                'status_id' => $statusId,
                'status_name' => $names[$statusId] ?? '',
            ];
        }
        return $out;
    }

    /**
     * Keep only user ids that are currently eligible for ACL.
     *
     * @param list<int> $userIds
     * @return list<int>
     */
    public static function filterEligibleUserIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $allowed = [];
        foreach (self::listEligibleStaff() as $u) {
            $allowed[(int)$u['id']] = true;
        }
        $out = [];
        foreach ($userIds as $uid) {
            $uid = (int)$uid;
            if ($uid > 0 && isset($allowed[$uid])) {
                $out[$uid] = true;
            }
        }
        return array_keys($out);
    }

    /**
     * Replace ACL staff list for an account. Empty list = superadmin only.
     * Non-eligible ids (no ledger / hidden / superadmin) are dropped.
     *
     * @param list<int> $userIds
     */
    public static function save(int $accountId, array $userIds): void
    {
        if ($accountId < 1 || !self::tableReady()) {
            return;
        }
        $ids = self::filterEligibleUserIds($userIds);
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM base_account_user_acl WHERE ID_ACCOUNT = ?')->execute([$accountId]);
        if ($ids === []) {
            return;
        }
        $st = $pdo->prepare('INSERT INTO base_account_user_acl (ID_ACCOUNT, ID_USER) VALUES (?, ?)');
        foreach ($ids as $uid) {
            $st->execute([$accountId, $uid]);
        }
    }
}
