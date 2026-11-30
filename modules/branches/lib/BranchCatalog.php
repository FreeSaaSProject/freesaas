<?php
declare(strict_types=1);

/**
 * Resolves effective product availability and prices for a branch:
 * 1) Branch CATALOG_ROOT_IDS folder tree (empty = all non-hidden folders)
 * 2) Per-product STATE override in base_branch_products (-1 inherit, 1 on, 0 off)
 * 3) Price: PRICE_OVERRIDE ?? product[branch.price_field] ?? product['price']
 */
final class BranchCatalog
{
    /** @var array<int,array<int,true>|null> branchId => allowed category id set (null = all categories) */
    private static $allowedCatsCache = [];

    public static function clearCache(): void
    {
        self::$allowedCatsCache = [];
    }

    /**
     * Allowed category IDs for $branchId, or null when all categories are allowed.
     *
     * @return array<int,true>|null
     */
    public static function allowedCategorySet(int $branchId): ?array
    {
        if ($branchId < 1) {
            return null;
        }
        if (array_key_exists($branchId, self::$allowedCatsCache)) {
            return self::$allowedCatsCache[$branchId];
        }
        $branch = BranchesRepository::find($branchId);
        if ($branch === null) {
            return self::$allowedCatsCache[$branchId] = null;
        }
        $roots = BranchesRepository::parseRootIds($branch['catalog_root_ids'] ?? []);
        if ($roots === [] || !Database::tableExists('base_categories')) {
            return self::$allowedCatsCache[$branchId] = null;
        }

        // Expand root folders to all descendants.
        $childrenByParent = [];
        $rows = Database::pdo()->query('SELECT id, parent_id FROM base_categories')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $cid = (int)($r['id'] ?? 0);
            $pid = (int)($r['parent_id'] ?? 0);
            if ($cid > 0) {
                $childrenByParent[$pid][] = $cid;
            }
        }
        $allowed = [];
        $queue = $roots;
        while ($queue !== []) {
            $cur = (int)array_shift($queue);
            if ($cur < 1 || isset($allowed[$cur])) {
                continue;
            }
            $allowed[$cur] = true;
            foreach ($childrenByParent[$cur] ?? [] as $child) {
                if (!isset($allowed[$child])) {
                    $queue[] = $child;
                }
            }
        }
        return self::$allowedCatsCache[$branchId] = $allowed;
    }

    /**
     * Whether a product row (or product ID) is available at $branchId.
     *
     * @param array<string,mixed>|int $product
     */
    public static function isProductAllowed($product, int $branchId): bool
    {
        if ($branchId < 1 || !BranchContext::isActive()) {
            return true;
        }
        if (is_int($product)) {
            if (!class_exists('ProductsRepository', false)) {
                return true;
            }
            $row = ProductsRepository::find($product);
            if ($row === null) {
                return false;
            }
            $product = $row;
        }
        $pid = (int)($product['id'] ?? $product['ID'] ?? 0);
        if ($pid < 1) {
            return false;
        }
        $overrides = BranchProductsRepository::forBranch($branchId);
        $ov = $overrides[$pid] ?? null;
        if ($ov !== null) {
            if ($ov['state'] === BranchProductsRepository::STATE_ENABLED) {
                return true;
            }
            if ($ov['state'] === BranchProductsRepository::STATE_DISABLED) {
                return false;
            }
        }
        $catSet = self::allowedCategorySet($branchId);
        if ($catSet === null) {
            return true;
        }
        $catId = (int)($product['category'] ?? 0);
        return $catId > 0 && isset($catSet[$catId]);
    }

    /**
     * Effective unit price of $product at $branchId.
     *
     * @param array<string,mixed> $product
     */
    public static function effectivePrice(array $product, int $branchId, string $defaultField = 'price'): float
    {
        if ($branchId > 0 && BranchContext::isActive()) {
            $pid = (int)($product['id'] ?? $product['ID'] ?? 0);
            if ($pid > 0) {
                $ov = BranchProductsRepository::forBranch($branchId)[$pid] ?? null;
                if ($ov !== null && $ov['price_override'] !== null) {
                    return (float)$ov['price_override'];
                }
            }
            $branch = BranchesRepository::find($branchId);
            if ($branch !== null) {
                $pf = (string)($branch['price_field'] ?? 'price');
                if (isset($product[$pf]) && (float)$product[$pf] > 0) {
                    return (float)$product[$pf];
                }
            }
        }
        if (isset($product[$defaultField]) && (float)$product[$defaultField] > 0) {
            return (float)$product[$defaultField];
        }
        return (float)($product['price'] ?? 0);
    }

    /**
     * Filter product rows for $branchId and overlay effective price onto `price` / `price3`.
     *
     * @param list<array<string,mixed>> $products
     * @return list<array<string,mixed>>
     */
    public static function filterProducts(array $products, int $branchId): array
    {
        if ($branchId < 1 || !BranchContext::isActive()) {
            return $products;
        }
        $out = [];
        foreach ($products as $p) {
            if (!self::isProductAllowed($p, $branchId)) {
                continue;
            }
            $eff = self::effectivePrice($p, $branchId);
            if ($eff > 0) {
                $p['branch_price'] = $eff;
                $p['price'] = $eff;
                if (array_key_exists('price3', $p)) {
                    $p['price3'] = $eff;
                }
            }
            $out[] = $p;
        }
        return $out;
    }
}
