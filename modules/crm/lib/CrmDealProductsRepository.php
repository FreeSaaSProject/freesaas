<?php
declare(strict_types=1);

/**
 * Deal line items. Soft catalog link: product_id>0 only when the catalog module is enabled,
 * otherwise a free-text title. Deal amount = SUM(lines) while at least one line exists.
 */
final class CrmDealProductsRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_crm_deal_products');
    }

    /** Catalog picker is available (soft dependency). */
    public static function catalogAvailable(): bool
    {
        return ModuleManager::isEnabled('catalog')
            && class_exists('ProductsRepository')
            && Database::tableExists('base_products');
    }

    /** @return array<int,string> product id => name (empty without catalog) */
    public static function productOptions(array $extraIds = []): array
    {
        if (!self::catalogAvailable()) {
            return [];
        }

        return ProductsRepository::namesIncluding($extraIds);
    }

    /** @return list<array<string,mixed>> */
    public static function forDeal(int $dealId): array
    {
        if ($dealId < 1 || !self::tableReady()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT id, deal_id, product_id, title, sku, qty, price, amount, sort
             FROM base_crm_deal_products WHERE deal_id = ? ORDER BY sort ASC, id ASC'
        );
        $st->execute([$dealId]);

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT id, deal_id, product_id, title, sku, qty, price, amount, sort
             FROM base_crm_deal_products WHERE id = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    public static function total(int $dealId): float
    {
        if ($dealId < 1 || !self::tableReady()) {
            return 0.0;
        }
        $st = Database::pdo()->prepare('SELECT COALESCE(SUM(amount), 0) FROM base_crm_deal_products WHERE deal_id = ?');
        $st->execute([$dealId]);

        return (float)$st->fetchColumn();
    }

    /**
     * @param array<string,mixed> $in product_id | title, sku, qty, price
     */
    public static function add(int $dealId, array $in): int
    {
        if (!self::tableReady() || CrmDealsRepository::find($dealId) === null) {
            throw new InvalidArgumentException(t('crm.err.deal_not_found'));
        }
        $productId = (int)($in['product_id'] ?? 0);
        $title = trim((string)($in['title'] ?? ''));
        $sku = trim((string)($in['sku'] ?? ''));
        $priceRaw = trim((string)($in['price'] ?? ''));
        $price = $priceRaw !== '' ? self::num($priceRaw) : null;

        if ($productId > 0) {
            if (!self::catalogAvailable()) {
                $productId = 0;
            } else {
                $p = ProductsRepository::find($productId);
                if ($p === null) {
                    throw new InvalidArgumentException(t('crm.err.product_not_found'));
                }
                if ($title === '') {
                    $title = trim((string)($p['name'] ?? ''));
                }
                if ($sku === '') {
                    $sku = trim((string)($p['onec_id'] ?? ''));
                }
                if ($price === null) {
                    $price = (float)($p['price'] ?? 0);
                }
            }
        }
        if ($title === '') {
            throw new InvalidArgumentException(t('crm.err.product_title'));
        }
        $qty = self::qty($in['qty'] ?? 1);
        $price = $price ?? 0.0;
        $pdo = Database::pdo();
        $sortSt = $pdo->prepare('SELECT COALESCE(MAX(sort), 0) + 1 FROM base_crm_deal_products WHERE deal_id = ?');
        $sortSt->execute([$dealId]);
        $pdo->prepare(
            'INSERT INTO base_crm_deal_products (deal_id, product_id, title, sku, qty, price, amount, sort)
             VALUES (?,?,?,?,?,?,?,?)'
        )->execute([
            $dealId,
            $productId,
            mb_substr($title, 0, 255),
            mb_substr($sku, 0, 64),
            $qty,
            $price,
            round($qty * $price, 2),
            (int)$sortSt->fetchColumn(),
        ]);
        $id = (int)$pdo->lastInsertId();
        self::recalc($dealId);

        return $id;
    }

    /** @param array<string,mixed> $in title?, sku?, qty?, price? */
    public static function update(int $id, array $in): int
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException(t('crm.err.product_line_not_found'));
        }
        $title = array_key_exists('title', $in) ? trim((string)$in['title']) : (string)$row['title'];
        if ($title === '') {
            throw new InvalidArgumentException(t('crm.err.product_title'));
        }
        $sku = array_key_exists('sku', $in) ? trim((string)$in['sku']) : (string)$row['sku'];
        $qty = array_key_exists('qty', $in) ? self::qty($in['qty']) : (float)$row['qty'];
        $price = array_key_exists('price', $in) ? self::num((string)$in['price']) : (float)$row['price'];
        Database::pdo()->prepare(
            'UPDATE base_crm_deal_products SET title = ?, sku = ?, qty = ?, price = ?, amount = ? WHERE id = ?'
        )->execute([mb_substr($title, 0, 255), mb_substr($sku, 0, 64), $qty, $price, round($qty * $price, 2), $id]);
        self::recalc((int)$row['deal_id']);

        return (int)$row['deal_id'];
    }

    public static function delete(int $id): int
    {
        $row = self::find($id);
        if ($row === null) {
            return 0;
        }
        Database::pdo()->prepare('DELETE FROM base_crm_deal_products WHERE id = ?')->execute([$id]);
        self::recalc((int)$row['deal_id']);

        return (int)$row['deal_id'];
    }

    public static function deleteForDeal(int $dealId): void
    {
        if ($dealId < 1 || !self::tableReady()) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_crm_deal_products WHERE deal_id = ?')->execute([$dealId]);
    }

    /** Deal amount := sum of lines (unchanged when the deal has no lines). Returns the amount now on the deal. */
    public static function recalc(int $dealId): float
    {
        $deal = CrmDealsRepository::find($dealId);
        if ($deal === null) {
            return 0.0;
        }
        $cnt = Database::pdo()->prepare('SELECT COUNT(*) FROM base_crm_deal_products WHERE deal_id = ?');
        $cnt->execute([$dealId]);
        if ((int)$cnt->fetchColumn() < 1) {
            return (float)$deal['amount'];
        }
        $sum = self::total($dealId);
        if (abs($sum - (float)$deal['amount']) > 0.004) {
            CrmDealsRepository::setAmount($dealId, $sum);
        }

        return $sum;
    }

    private static function num(string $raw): float
    {
        $v = (float)str_replace([' ', "\u{00A0}", ','], ['', '', '.'], $raw);

        return $v < 0 ? 0.0 : $v;
    }

    /** @param mixed $raw */
    private static function qty($raw): float
    {
        $q = self::num((string)$raw);

        return $q > 0 ? $q : 1.0;
    }
}
