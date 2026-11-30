<?php
declare(strict_types=1);

/**
 * Runtime branch context, ACL checks, and SQL scoping helpers.
 *
 * Semantics of ID_BRANCH:
 *   0  = network-wide / shared entity (or legacy row before branches)
 *   >0 = owned by a specific branch in base_branches
 */
final class BranchContext
{
    public const SESSION_KEY = 'active_branch_id';
    public const PREF_KEY = 'branches.active_id';
    public const GUEST_SESSION_KEY = 'sites_branch_id';

    /**
     * True when branches module is booted AND at least one enabled branch exists.
     */
    public static function isActive(): bool
    {
        if (!class_exists('ModuleManager', false) || !ModuleManager::isEnabled('branches')) {
            return false;
        }
        return BranchesRepository::all(true) !== [];
    }

    /**
     * Full network access: superadmin or role flag BRANCHES_ALL (call center, accounting, HQ).
     */
    public static function hasNetworkAccess(?int $userId = null): bool
    {
        if ($userId === null || $userId === Auth::userId()) {
            if (!Auth::check()) {
                return false;
            }
            return Auth::isSuperAdmin() || Auth::capability('BRANCHES_ALL');
        }
        if ($userId < 1 || !class_exists('UsersRepository', false)) {
            return false;
        }
        $u = UsersRepository::findForEdit($userId);
        if (!$u) {
            return false;
        }
        $stId = (int)($u['ID_STATUS'] ?? 0);
        if ($stId < 1) {
            return false;
        }
        if (UsersRepository::statusIsSuperadmin($stId)) {
            return true;
        }
        if (Database::tableExists('base_admin_statuses') && Database::columnExists('base_admin_statuses', 'BRANCHES_ALL')) {
            $st = Database::pdo()->prepare('SELECT BRANCHES_ALL FROM base_admin_statuses WHERE ID = ? LIMIT 1');
            $st->execute([$stId]);
            return (int)$st->fetchColumn() > 0;
        }
        return false;
    }

    /**
     * Enabled branch IDs accessible to the current (or given) staff user.
     *
     * @return list<int>
     */
    public static function allowedBranchIds(?int $userId = null): array
    {
        $enabled = array_keys(BranchesRepository::names(true));
        if ($enabled === []) {
            return [];
        }
        $uid = $userId ?? (Auth::check() ? Auth::userId() : 0);
        if ($uid < 1) {
            return [];
        }
        if (self::hasNetworkAccess($uid)) {
            return array_map('intval', $enabled);
        }
        $assigned = StaffBranchesRepository::branchIdsForUser($uid);
        $enMap = array_fill_keys(array_map('intval', $enabled), true);
        $out = [];
        foreach ($assigned as $bid) {
            if (isset($enMap[$bid])) {
                $out[] = $bid;
            }
        }
        return $out;
    }

    /**
     * Whether the user can choose "0" (All accessible / network view) in the switcher.
     */
    public static function canViewAll(?int $userId = null): bool
    {
        if (self::hasNetworkAccess($userId)) {
            return true;
        }
        return count(self::allowedBranchIds($userId)) > 1;
    }

    public static function canAccessBranch(int $branchId, bool $allowZero = true, ?int $userId = null): bool
    {
        if (!self::isActive()) {
            return true;
        }
        if ($branchId <= 0) {
            return $allowZero && (self::hasNetworkAccess($userId) || self::canViewAll($userId));
        }
        return in_array($branchId, self::allowedBranchIds($userId), true);
    }

    public static function assertBranchAccess(int $branchId, bool $allowZero = true): void
    {
        // System contexts (CLI, cron, legacy API, MCP) have no staff ACL to enforce.
        if (!Auth::check()) {
            return;
        }
        if (!self::canAccessBranch($branchId, $allowZero)) {
            throw new RuntimeException(t('branches.err.forbidden'));
        }
    }

    /**
     * Current active branch ID in admin session (0 = all allowed / network).
     */
    public static function currentBranchId(): int
    {
        if (!self::isActive() || !Auth::check()) {
            return 0;
        }
        $allowed = self::allowedBranchIds();
        if ($allowed === []) {
            return 0;
        }

        $raw = null;
        if (isset($_SESSION[self::SESSION_KEY])) {
            $raw = (int)$_SESSION[self::SESSION_KEY];
        } elseif (class_exists('UserPrefsRepository', false)) {
            $pref = UserPrefsRepository::get(Auth::userId(), self::PREF_KEY);
            if ($pref !== null && $pref !== '') {
                $raw = (int)$pref;
            }
        }

        if ($raw === null) {
            if (self::hasNetworkAccess()) {
                $raw = 0;
            } else {
                $def = StaffBranchesRepository::defaultBranchIdForUser(Auth::userId());
                $raw = ($def > 0 && in_array($def, $allowed, true)) ? $def : $allowed[0];
            }
        }

        if ($raw === 0) {
            if (self::canViewAll()) {
                $_SESSION[self::SESSION_KEY] = 0;
                return 0;
            }
            $clamped = $allowed[0];
            $_SESSION[self::SESSION_KEY] = $clamped;
            return $clamped;
        }

        if (in_array($raw, $allowed, true)) {
            $_SESSION[self::SESSION_KEY] = $raw;
            return $raw;
        }

        $fallback = self::hasNetworkAccess() ? 0 : $allowed[0];
        $_SESSION[self::SESSION_KEY] = $fallback;
        return $fallback;
    }

    /**
     * Switch active branch in admin session + user prefs.
     */
    public static function switchBranch(int $branchId): int
    {
        $branchId = max(0, $branchId);
        if (!self::isActive() || !Auth::check()) {
            return 0;
        }
        if ($branchId === 0) {
            if (!self::canViewAll()) {
                throw new RuntimeException(t('branches.err.forbidden'));
            }
        } elseif (!in_array($branchId, self::allowedBranchIds(), true)) {
            throw new RuntimeException(t('branches.err.forbidden'));
        }
        $_SESSION[self::SESSION_KEY] = $branchId;
        if (class_exists('UserPrefsRepository', false)) {
            UserPrefsRepository::set(Auth::userId(), self::PREF_KEY, (string)$branchId);
        }
        return $branchId;
    }

    /**
     * Resolve effective branch filter for list/calendar screens:
     * explicit ?branch= / ?branch_id= overrides currentBranchId() within user's ACL.
     */
    public static function resolveRequestBranchId(?int $explicit = null): int
    {
        if (!self::isActive()) {
            return 0;
        }
        if ($explicit !== null && $explicit > 0) {
            if (self::canAccessBranch($explicit, false)) {
                return $explicit;
            }
        }
        return self::currentBranchId();
    }

    /**
     * Build SQL WHERE fragment + params for a table column `ID_BRANCH`.
     *
     * @return array{sql:string,params:list<int>}
     */
    public static function sqlFilter(
        string $qualifiedCol,
        ?int $explicitBranchId = null,
        bool $includeSharedZero = false
    ): array {
        if (!self::isActive() || !Auth::check()) {
            return ['sql' => '', 'params' => []];
        }
        $target = ($explicitBranchId !== null && $explicitBranchId >= 0)
            ? $explicitBranchId
            : self::currentBranchId();

        if ($target > 0) {
            if (!self::canAccessBranch($target, false)) {
                return ['sql' => '1=0', 'params' => []];
            }
            if ($includeSharedZero) {
                return ['sql' => "($qualifiedCol = ? OR $qualifiedCol = 0)", 'params' => [$target]];
            }
            return ['sql' => "$qualifiedCol = ?", 'params' => [$target]];
        }

        // target === 0 ("All accessible")
        if (self::hasNetworkAccess()) {
            return ['sql' => '', 'params' => []];
        }

        $allowed = self::allowedBranchIds();
        if ($allowed === []) {
            return $includeSharedZero
                ? ['sql' => "$qualifiedCol = 0", 'params' => []]
                : ['sql' => '1=0', 'params' => []];
        }
        $ph = implode(',', array_fill(0, count($allowed), '?'));
        if ($includeSharedZero) {
            return ['sql' => "($qualifiedCol IN ($ph) OR $qualifiedCol = 0)", 'params' => $allowed];
        }
        return ['sql' => "$qualifiedCol IN ($ph)", 'params' => $allowed];
    }

    /**
     * Branch options for form pickers (entity edit / create).
     *
     * @return array<int,string>
     */
    public static function pickerOptions(bool $includeSharedZero = true, int $keepBranchId = 0): array
    {
        if (!self::isActive()) {
            return [];
        }
        $out = [];
        if ($includeSharedZero && self::hasNetworkAccess()) {
            $out[0] = t('branches.field.shared_zero');
        }
        $names = BranchesRepository::names(false);
        foreach (self::allowedBranchIds() as $bid) {
            if (isset($names[$bid])) {
                $out[$bid] = $names[$bid];
            }
        }
        if ($keepBranchId > 0 && !isset($out[$keepBranchId]) && isset($names[$keepBranchId])) {
            $out[$keepBranchId] = $names[$keepBranchId];
        }
        return $out;
    }

    /**
     * Default branch ID for a new operational record (shift, event, order, stock, account).
     */
    public static function defaultForWrite(bool $allowZero = false): int
    {
        if (!self::isActive()) {
            return 0;
        }
        $cur = self::currentBranchId();
        if ($cur > 0) {
            return $cur;
        }
        if ($allowZero && self::hasNetworkAccess()) {
            return 0;
        }
        $allowed = self::allowedBranchIds();
        return $allowed[0] ?? 0;
    }

    /**
     * Strict write guard for branch-bound records (shift, visit, order, procedure, table, resource, cabinet).
     * ID_BRANCH = 0 there means "not assigned" and is not accepted from an interactive staff session.
     * Single enabled branch → that branch. Non-interactive contexts (cron, storefront guest, MCP) pass through.
     */
    public static function requireWriteBranch(int $branchId): int
    {
        if (!self::isActive() || $branchId > 0) {
            return max(0, $branchId);
        }
        $enabled = array_keys(BranchesRepository::names(true));
        if (count($enabled) === 1) {
            return (int)$enabled[0];
        }
        if (!Auth::check()) {
            return 0;
        }
        throw new InvalidArgumentException(t('branches.err.branch_required'));
    }

    /**
     * Staff with explicit branch assignments may only work in those branches.
     * Network-wide roles and staff without assignments are not restricted here (see readiness report).
     */
    public static function assertOperatorInBranch(int $operatorId, int $branchId): void
    {
        if (!self::isActive() || $operatorId < 1 || $branchId < 1) {
            return;
        }
        if (self::hasNetworkAccess($operatorId)) {
            return;
        }
        $assigned = StaffBranchesRepository::branchIdsForUser($operatorId);
        if ($assigned !== [] && !in_array($branchId, $assigned, true)) {
            throw new RuntimeException(t('branches.err.operator_branch'));
        }
    }

    /**
     * Storefront branch resolution: host's fixed ID_BRANCH (>0), or guest-picked branch on network host.
     */
    public static function storefrontBranchId(): int
    {
        if (!self::isActive()) {
            return 0;
        }
        if (class_exists('SitesHostContext', false)) {
            $host = SitesHostContext::current();
            $hostBranch = (int)($host['id_branch'] ?? 0);
            if ($hostBranch > 0 && BranchesRepository::find($hostBranch) !== null) {
                return $hostBranch;
            }
        }
        $guestBranch = (int)($_SESSION[self::GUEST_SESSION_KEY] ?? 0);
        if ($guestBranch > 0) {
            $b = BranchesRepository::find($guestBranch);
            if ($b !== null && !empty($b['enabled'])) {
                return $guestBranch;
            }
        }
        return 0;
    }

    public static function setStorefrontBranchId(int $branchId): void
    {
        $branchId = max(0, $branchId);
        if ($branchId > 0) {
            $b = BranchesRepository::find($branchId);
            if ($b === null || empty($b['enabled'])) {
                $branchId = 0;
            }
        }
        $_SESSION[self::GUEST_SESSION_KEY] = $branchId;
    }
}
