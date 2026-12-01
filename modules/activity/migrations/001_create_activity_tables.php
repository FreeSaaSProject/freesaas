<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_activity_targets` (
            `ID` SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `MODULE` VARCHAR(32) NOT NULL,
            `ENTITY` VARCHAR(32) NOT NULL,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_module_entity` (`MODULE`, `ENTITY`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_activity_log` (
            `ID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `TS` INT UNSIGNED NOT NULL,
            `ID_USER` INT UNSIGNED NOT NULL,
            `ID_TARGET` SMALLINT UNSIGNED NOT NULL,
            `OP` TINYINT UNSIGNED NOT NULL,
            `ID_ENTITY` INT UNSIGNED NOT NULL DEFAULT 0,
            `CNT` SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            `CHANNEL` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            PRIMARY KEY (`ID`),
            KEY `idx_ts_user` (`TS`, `ID_USER`),
            KEY `idx_user_ts` (`ID_USER`, `TS`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_activity_days` (
            `YMD` DATE NOT NULL,
            `ID_USER` INT UNSIGNED NOT NULL,
            `FIRST_TS` INT UNSIGNED NOT NULL DEFAULT 0,
            `LAST_TS` INT UNSIGNED NOT NULL DEFAULT 0,
            `SPAN_MIN` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `ACTIVE_MIN` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            `TOTAL_ACTIONS` INT UNSIGNED NOT NULL DEFAULT 0,
            `VIEWS_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `CREATES_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATES_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `DELETES_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `CALLS_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `CLIENTS_TOUCHED` INT UNSIGNED NOT NULL DEFAULT 0,
            `DEALS_TOUCHED` INT UNSIGNED NOT NULL DEFAULT 0,
            `ENTITIES_TOUCHED` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`YMD`, `ID_USER`),
            KEY `idx_user_ymd` (`ID_USER`, `YMD`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_activity_daily` (
            `YMD` DATE NOT NULL,
            `ID_USER` INT UNSIGNED NOT NULL,
            `ID_TARGET` SMALLINT UNSIGNED NOT NULL,
            `OP` TINYINT UNSIGNED NOT NULL,
            `EVENTS_CNT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UNIQUE_ENTITIES` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`YMD`, `ID_USER`, `ID_TARGET`, `OP`),
            KEY `idx_user_ymd` (`ID_USER`, `YMD`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
