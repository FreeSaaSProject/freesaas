<?php
declare(strict_types=1);

/**
 * Multi-branch core tables: dictionary, staff branch ACL, and per-branch product/price overrides.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_branches (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            NAME VARCHAR(255) NOT NULL DEFAULT '',
            CODE VARCHAR(64) NOT NULL DEFAULT '',
            ADDRESS VARCHAR(255) NOT NULL DEFAULT '',
            TEL VARCHAR(64) NOT NULL DEFAULT '',
            HOUR_START TINYINT UNSIGNED NULL DEFAULT NULL,
            MINUTE_START TINYINT UNSIGNED NULL DEFAULT NULL,
            HOUR_END TINYINT UNSIGNED NULL DEFAULT NULL,
            MINUTE_END TINYINT UNSIGNED NULL DEFAULT NULL,
            CATALOG_ROOT_IDS TEXT NULL,
            PRICE_FIELD VARCHAR(16) NOT NULL DEFAULT 'price',
            ENABLED TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            NUM INT NOT NULL DEFAULT 0,
            DT_CREATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_branches_enabled_num (ENABLED, NUM),
            KEY idx_branches_code (CODE)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_staff_branches (
            USER_ID INT UNSIGNED NOT NULL DEFAULT 0,
            BRANCH_ID INT UNSIGNED NOT NULL DEFAULT 0,
            IS_DEFAULT TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (USER_ID, BRANCH_ID),
            KEY idx_staff_branches_branch (BRANCH_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_branch_products (
            BRANCH_ID INT UNSIGNED NOT NULL DEFAULT 0,
            PRODUCT_ID INT UNSIGNED NOT NULL DEFAULT 0,
            STATE TINYINT NOT NULL DEFAULT -1,
            PRICE_OVERRIDE DOUBLE NULL DEFAULT NULL,
            PRIMARY KEY (BRANCH_ID, PRODUCT_ID),
            KEY idx_branch_products_product (PRODUCT_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
