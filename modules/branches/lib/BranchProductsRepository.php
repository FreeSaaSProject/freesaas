<?php
declare(strict_types=1);

/**
 * Per-branch product availability and price override storage (base_branch_products).
 *
 * STATE values:
 *   -1 = inherit from branch's CATALOG_ROOT_IDS rule
 *    1 = explicitly enabled on this branch
 *    0 = explicitly disabled on this branch
 */
final class BranchProductsRepository
{
    public const STATE_INHERIT = -1;
    public const STATE_ENABLED = 1;
    public const STATE_DISABLED = 0;

    /** @var array<int,array<int,array{state:int,price_override:float|null}>> */
    private static $byBranchCache = [];

    public static function tableReady(): bool
    {
        return Database::tableExists('base_branch_products');
    }

    public static function clearCache(): void
    {
        self::$byBranchCache = [];
    }

    /**
     * @return array<int,array{state:int,price_override:float|null}> productId => row
     */
    public static function forBranch(int $branchId): array
    {
        if ($branchId < 1 || !self::tableReady()) {
            return [];
        }
        if (isset(self::$byBranchCache[$branchId])) {
            return self::$byBranchCache[$branchId];
        }
        $st = Database::pdo()->prepare(
            'SELECT PRODUCT_ID, STATE, PRICE_OVERRIDE FROM base_branch_products WHERE BRANCH_ID = ?'
        );
        $st->execute([$branchId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $pid = (int)($r['PRODUCT_ID'] ?? 0);
            if ($pid < 1) {
                continue;
            }
            $state = (int)($r['STATE'] ?? self::STATE_INHERIT);
            if (!in_array($state, [self::STATE_INHERIT, self::STATE_ENABLED, self::STATE_DISABLED], true)) {
                $state = self::STATE_INHERIT;
            }
            $override = $r['PRICE_OVERRIDE'] !== null ? (float)$r['PRICE_OVERRIDE'] : null;
            $out[$pid] = [
                'state' => $state,
                'price_override' => $override,
            ];
        }
        return self::$byBranchCache[$branchId] = $out;
    }

    /**
     * @return array<int,array{state:int,price_override:float|null}> branchId => row
     */
    public static function forProduct(int $productId): array
    {
        if ($productId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT BRANCH_ID, STATE, PRICE_OVERRIDE FROM base_branch_products WHERE PRODUCT_ID = ?'
        );
        $st->execute([$productId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $bid = (int)($r['BRANCH_ID'] ?? 0);
            if ($bid < 1) {
                continue;
            }
            $state = (int)($r['STATE'] ?? self::STATE_INHERIT);
            if (!in_array($state, [self::STATE_INHERIT, self::STATE_ENABLED, self::STATE_DISABLED], true)) {
                $state = self::STATE_INHERIT;
            }
            $out[$bid] = [
                'state' => $state,
                'price_override' => $r['PRICE_OVERRIDE'] !== null ? (float)$r['PRICE_OVERRIDE'] : null,
            ];
        }
        return $out;
    }

    /**
     * Upsert or prune a single (branch, product) override.
     */
    public static function upsert(int $branchId, int $productId, int $state, ?float $priceOverride): void
    {
        if ($branchId < 1 || $productId < 1 || !self::tableReady()) {
            return;
        }
        if (!in_array($state, [self::STATE_INHERIT, self::STATE_ENABLED, self::STATE_DISABLED], true)) {
            $state = self::STATE_INHERIT;
        }
        if ($priceOverride !== null && $priceOverride < 0) {
            $priceOverride = null;
        }
        $pdo = Database::pdo();
        if ($state === self::STATE_INHERIT && $priceOverride === null) {
            $pdo->prepare(
                'DELETE FROM base_branch_products WHERE BRANCH_ID = ? AND PRODUCT_ID = ?'
            )->execute([$branchId, $productId]);
        } else {
            $pdo->prepare(
                'INSERT INTO base_branch_products (BRANCH_ID, PRODUCT_ID, STATE, PRICE_OVERRIDE)
                 VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE STATE = VALUES(STATE), PRICE_OVERRIDE = VALUES(PRICE_OVERRIDE)'
            )->execute([$branchId, $productId, $state, $priceOverride]);
        }
        unset(self::$byBranchCache[$branchId]);
    }

    /**
     * Save overrides posted from /products/{id}/edit.
     *
     * @param array<string,mixed> $post
     */
    public static function saveFromProductPost(int $productId, array $post): void
    {
        if ($productId < 1 || !self::tableReady()) {
            return;
        }
        $states = is_array($post['branch_state'] ?? null) ? $post['branch_state'] : [];
        $prices = is_array($post['branch_price'] ?? null) ? $post['branch_price'] : [];

        foreach (BranchesRepository::all(false) as $b) {
            $bid = (int)$b['id'];
            if (!BranchContext::canAccessBranch($bid, false)) {
                continue;
            }
            if (!array_key_exists($bid, $states) && !array_key_exists((string)$bid, $states)
                && !array_key_exists($bid, $prices) && !array_key_exists((string)$bid, $prices)
            ) {
                continue;
            }
            $stRaw = $states[$bid] ?? $states[(string)$bid] ?? self::STATE_INHERIT;
            $prRaw = trim((string)($prices[$bid] ?? $prices[(string)$bid] ?? ''));
            $override = self::parsePrice($prRaw);
            self::upsert($bid, $productId, (int)$stRaw, $override);
        }
    }

    /**
     * Save bulk matrix posted from /branches/{id}/catalog.
     *
     * @param array<string,mixed> $post
     */
    public static function saveMatrixForBranch(int $branchId, array $post): void
    {
        if ($branchId < 1 || !self::tableReady()) {
            return;
        }
        $states = is_array($post['state'] ?? null) ? $post['state'] : [];
        $prices = is_array($post['price_override'] ?? null) ? $post['price_override'] : [];
        $pids = [];
        foreach (array_keys($states) as $k) {
            $pids[(int)$k] = true;
        }
        foreach (array_keys($prices) as $k) {
            $pids[(int)$k] = true;
        }
        foreach (array_keys($pids) as $pid) {
            if ($pid < 1) {
                continue;
            }
            $stRaw = $states[$pid] ?? $states[(string)$pid] ?? self::STATE_INHERIT;
            $prRaw = trim((string)($prices[$pid] ?? $prices[(string)$pid] ?? ''));
            self::upsert($branchId, $pid, (int)$stRaw, self::parsePrice($prRaw));
        }
    }

    public static function resetBranch(int $branchId): void
    {
        if ($branchId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_branch_products WHERE BRANCH_ID = ?')->execute([$branchId]);
        unset(self::$byBranchCache[$branchId]);
    }

    private static function parsePrice(string $raw): ?float
    {
        $raw = str_replace([' ', ','], ['', '.'], trim($raw));
        if ($raw === '' || !is_numeric($raw)) {
            return null;
        }
        $val = (float)$raw;
        return $val >= 0 ? $val : null;
    }
}
