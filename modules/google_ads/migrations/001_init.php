<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `base_google_ads_account` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `CUSTOMER_ID` VARCHAR(20) NOT NULL DEFAULT "",
            `NAME` VARCHAR(255) NOT NULL DEFAULT "",
            `CURRENCY` CHAR(3) NOT NULL DEFAULT "USD",
            `LAST_INGEST_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `ENABLED` TINYINT(1) NOT NULL DEFAULT 1,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uniq_ga_customer` (`CUSTOMER_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // PERIOD = calendar month YYYY-MM (YEAR_MONTH is a reserved MySQL word).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `base_google_ads_month` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ACCOUNT_ID` INT UNSIGNED NOT NULL,
            `PERIOD` CHAR(7) NOT NULL,
            `SPEND` DECIMAL(14,2) NOT NULL DEFAULT 0,
            `CLICKS` INT UNSIGNED NOT NULL DEFAULT 0,
            `IMPRESSIONS` INT UNSIGNED NOT NULL DEFAULT 0,
            `SOURCE` VARCHAR(16) NOT NULL DEFAULT "script",
            `SYNCED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uniq_ga_month` (`ACCOUNT_ID`, `PERIOD`),
            KEY `idx_ga_period` (`PERIOD`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
