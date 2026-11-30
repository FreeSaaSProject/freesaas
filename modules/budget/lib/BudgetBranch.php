<?php
declare(strict_types=1);

/**
 * Branch levels of the budget: -1 = all branches (read only, sums), 0 = network level (shared accounts and
 * network-wide articles), >0 = one branch. Thin wrapper over BranchContext; without the branches module
 * everything lives on level 0.
 */
final class BudgetBranch
{
    public const ALL = -1;

    /** @var array<int,?list<int>> */
    private static array $accountCache = [];

    private static ?bool $anyAssigned = null;

    /** @var array<int,bool> */
    private static array $hasAccountsCache = [];

    public static function isActive(): bool
    {
        return ModuleManager::isEnabled('branches')
            && class_exists('BranchContext')
            && BranchContext::isActive();
    }

    /** Branch for the current request (`branch` = all | 0 | id), clamped to what the user may see. */
    public static function requestId(): int
    {
        if (!self::isActive()) {
            return 0;
        }
        $network = BranchContext::hasNetworkAccess();
        $raw = $_REQUEST['branch'] ?? null;
        if (is_string($raw) || is_int($raw)) {
            $raw = trim((string)$raw);
            if ($raw === 'all' && $network) {
                return self::ALL;
            }
            if ($raw !== '' && ctype_digit($raw)) {
                $id = (int)$raw;
                if ($id === 0 && $network) {
                    return 0;
                }
                if ($id > 0 && BranchContext::canAccessBranch($id, false)) {
                    return $id;
                }
            }
        }
        $cur = BranchContext::currentBranchId();
        if ($cur > 0) {
            return $cur;
        }
        if ($network) {
            return self::ALL;
        }
        $allowed = BranchContext::allowedBranchIds();
        return $allowed[0] ?? 0;
    }

    public static function canWrite(int $branchId): bool
    {
        if ($branchId < 0) {
            return false;
        }
        if (!self::isActive()) {
            return $branchId === 0;
        }
        if (!Auth::check()) {
            // System contexts (CLI, agent token, seed): no staff ACL; a branch must exist.
            return $branchId === 0 || BranchesRepository::find($branchId) !== null;
        }
        if ($branchId === 0) {
            return BranchContext::hasNetworkAccess();
        }
        return BranchContext::canAccessBranch($branchId, false);
    }

    /** @return list<array{id:int,name:string}> */
    public static function options(): array
    {
        if (!self::isActive()) {
            return [];
        }
        $out = [];
        if (BranchContext::hasNetworkAccess()) {
            $out[] = ['id' => self::ALL, 'name' => t('budget.branch.all')];
            $out[] = ['id' => 0, 'name' => t('budget.branch.network')];
        }
        foreach (BranchContext::pickerOptions(false) as $id => $name) {
            if ((int)$id > 0) {
                $out[] = ['id' => (int)$id, 'name' => (string)$name];
            }
        }
        return $out;
    }

    /**
     * Ledger accounts of a branch level, or null when facts are not filtered by account (branches inactive,
     * all branches, or no account bound to a branch yet — then the whole ledger is the network level and a
     * branch has no account of its own: []).
     *
     * @return list<int>|null
     */
    public static function accountIds(int $branchId): ?array
    {
        if ($branchId < 0 || !self::isActive()) {
            return null;
        }
        if (array_key_exists($branchId, self::$accountCache)) {
            return self::$accountCache[$branchId];
        }
        $ids = null;
        if (self::anyAccountAssigned()) {
            $st = Database::pdo()->prepare('SELECT ID FROM base_accounts WHERE ID_BRANCH = ? ORDER BY ID');
            $st->execute([$branchId]);
            $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        } elseif ($branchId > 0) {
            $ids = [];
        }
        self::$accountCache[$branchId] = $ids;
        return $ids;
    }

    /** Does a branch level own at least one ledger account? Network (0) and «all» (-1) are never «empty». */
    public static function hasAccounts(int $branchId): bool
    {
        if ($branchId <= 0) {
            return true;
        }
        if (array_key_exists($branchId, self::$hasAccountsCache)) {
            return self::$hasAccountsCache[$branchId];
        }
        $has = false;
        if (Database::tableExists('base_accounts') && Database::columnExists('base_accounts', 'ID_BRANCH')) {
            $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_accounts WHERE ID_BRANCH = ?');
            $st->execute([$branchId]);
            $has = (int)$st->fetchColumn() > 0;
        }
        self::$hasAccountsCache[$branchId] = $has;
        return $has;
    }

    /**
     * Notices of a branch level for pages and JSON (`notices[]`): `branch_no_accounts` when the selected branch has
     * no ledger accounts bound, so every fact is empty. Each notice: code, message, links[] {href,label}.
     *
     * @return list<array{code:string,message:string,links:list<array{href:string,label:string}>}>
     */
    public static function notices(int $branchId): array
    {
        if (!self::isActive() || $branchId <= 0 || self::hasAccounts($branchId)) {
            return [];
        }
        $links = [];
        if (ModuleManager::isEnabled('ledger') && Auth::can('ledger.view')) {
            $links[] = ['href' => '/ledger/accounts', 'label' => t('budget.branch.bind_accounts')];
        }
        if (BranchContext::hasNetworkAccess()) {
            $links[] = ['href' => self::networkHref(), 'label' => t('budget.branch.open_network')];
        }
        return [[
            'code' => 'branch_no_accounts',
            'message' => t('budget.branch.no_accounts'),
            'links' => $links,
        ]];
    }

    /** The current page with `branch=0` (network level); other query parameters are kept. */
    public static function networkHref(): string
    {
        $q = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_scalar($v) && !in_array($k, ['branch', 'format'], true)) {
                $q[$k] = (string)$v;
            }
        }
        $q['branch'] = '0';
        return rtrim(request_path(), '/') . '?' . http_build_query($q);
    }

    public static function label(int $branchId): string
    {
        if ($branchId < 0) {
            return t('budget.branch.all');
        }
        if ($branchId === 0) {
            return t('budget.branch.network');
        }
        if (class_exists('BranchesRepository')) {
            $names = BranchesRepository::names(false);
            if (isset($names[$branchId])) {
                return (string)$names[$branchId];
            }
        }
        return '#' . $branchId;
    }

    private static function anyAccountAssigned(): bool
    {
        if (self::$anyAssigned === null) {
            self::$anyAssigned = Database::tableExists('base_accounts')
                && Database::columnExists('base_accounts', 'ID_BRANCH')
                && (int)Database::pdo()->query('SELECT COUNT(*) FROM base_accounts WHERE ID_BRANCH > 0')->fetchColumn() > 0;
        }
        return self::$anyAssigned;
    }
}
