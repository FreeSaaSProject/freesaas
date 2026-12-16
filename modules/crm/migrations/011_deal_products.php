<?php
declare(strict_types=1);

/** Deal line items (soft catalog link: product_id=0 means free-text title). */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_crm_deal_products (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            deal_id INT UNSIGNED NOT NULL DEFAULT 0,
            product_id INT UNSIGNED NOT NULL DEFAULT 0,
            title VARCHAR(255) NOT NULL DEFAULT '',
            sku VARCHAR(64) NOT NULL DEFAULT '',
            qty DECIMAL(12,3) NOT NULL DEFAULT 1,
            price DECIMAL(18,2) NOT NULL DEFAULT 0,
            amount DECIMAL(18,2) NOT NULL DEFAULT 0,
            sort INT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_crm_dp_deal (deal_id, sort),
            KEY idx_crm_dp_product (product_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
