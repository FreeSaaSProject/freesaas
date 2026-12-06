<?php
declare(strict_types=1);

/**
 * Canonical import hub tables (RM-12 / RM-21).
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_import_id_map` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `SOURCE` VARCHAR(32) NOT NULL DEFAULT '',
            `TENANT` VARCHAR(191) NOT NULL DEFAULT '',
            `ENTITY` VARCHAR(64) NOT NULL DEFAULT '',
            `EXT_ID` VARCHAR(128) NOT NULL DEFAULT '',
            `LOCAL_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_import_map` (`SOURCE`, `TENANT`, `ENTITY`, `EXT_ID`),
            KEY `idx_import_local` (`SOURCE`, `ENTITY`, `LOCAL_ID`),
            KEY `idx_import_tenant` (`SOURCE`, `TENANT`, `ENTITY`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_import_batches` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `SOURCE` VARCHAR(32) NOT NULL DEFAULT '',
            `TENANT` VARCHAR(191) NOT NULL DEFAULT '',
            `EXTERNAL_BATCH_ID` VARCHAR(191) NOT NULL DEFAULT '',
            `STATUS` VARCHAR(24) NOT NULL DEFAULT 'dry_run',
            `CREATED` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED` INT UNSIGNED NOT NULL DEFAULT 0,
            `SKIPPED` INT UNSIGNED NOT NULL DEFAULT 0,
            `ERRORS` INT UNSIGNED NOT NULL DEFAULT 0,
            `META_JSON` MEDIUMTEXT NULL,
            `DT_CREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `ID_USER` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_import_batch` (`SOURCE`, `EXTERNAL_BATCH_ID`),
            KEY `idx_import_batch_status` (`STATUS`, `DT_CREATE`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_import_batch_items` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ID_BATCH` INT UNSIGNED NOT NULL DEFAULT 0,
            `ENTITY` VARCHAR(64) NOT NULL DEFAULT '',
            `EXTERNAL_ID` VARCHAR(128) NOT NULL DEFAULT '',
            `LOCAL_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `ACTION` VARCHAR(16) NOT NULL DEFAULT 'skip',
            `PAYLOAD_JSON` MEDIUMTEXT NULL,
            `ERROR` VARCHAR(512) NOT NULL DEFAULT '',
            PRIMARY KEY (`ID`),
            KEY `idx_import_items_batch` (`ID_BATCH`),
            KEY `idx_import_items_entity` (`ID_BATCH`, `ENTITY`, `EXTERNAL_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_import_mapping_cache` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `SCHEMA_KEY` VARCHAR(64) NOT NULL DEFAULT '',
            `HEADERS_HASH` VARCHAR(64) NOT NULL DEFAULT '',
            `MAPPING_JSON` MEDIUMTEXT NULL,
            `DT_UPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_import_mapping` (`SCHEMA_KEY`, `HEADERS_HASH`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
