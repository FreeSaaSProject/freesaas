<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `base_yandex_direct_account` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `LOGIN` VARCHAR(128) NOT NULL DEFAULT "",
            `NAME` VARCHAR(255) NOT NULL DEFAULT "",
            `CURRENCY` CHAR(3) NOT NULL DEFAULT "RUB",
            `TOKEN_ENCRYPTED` TEXT NULL,
            `REFRESH_ENCRYPTED` TEXT NULL,
            `EXPIRES_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `LAST_SYNC_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `LAST_SYNC_MSG` VARCHAR(255) NOT NULL DEFAULT "",
            `ENABLED` TINYINT(1) NOT NULL DEFAULT 1,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uniq_yd_login` (`LOGIN`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // PERIOD = calendar month YYYY-MM (YEAR_MONTH is a reserved MySQL word).
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `base_yandex_direct_month` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ACCOUNT_ID` INT UNSIGNED NOT NULL,
            `PERIOD` CHAR(7) NOT NULL,
            `SPEND` DECIMAL(14,2) NOT NULL DEFAULT 0,
            `CLICKS` INT UNSIGNED NOT NULL DEFAULT 0,
            `IMPRESSIONS` INT UNSIGNED NOT NULL DEFAULT 0,
            `SOURCE` VARCHAR(16) NOT NULL DEFAULT "manual",
            `SYNCED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uniq_yd_month` (`ACCOUNT_ID`, `PERIOD`),
            KEY `idx_yd_period` (`PERIOD`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
