<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `base_yandex_maps_branches` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ID_BRANCH` INT UNSIGNED NOT NULL DEFAULT 0,
            `ORG_ID` VARCHAR(64) NOT NULL DEFAULT "",
            `MAP_URL` VARCHAR(512) NOT NULL DEFAULT "",
            `WIDGET_HTML` TEXT NULL,
            `BOOKING_URL_OVERRIDE` VARCHAR(512) NOT NULL DEFAULT "",
            `ENABLED` TINYINT(1) NOT NULL DEFAULT 1,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uniq_ym_branch` (`ID_BRANCH`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `base_yandex_maps_services` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ID_PRODUCT` INT UNSIGNED NOT NULL,
            `EXPORT_ENABLED` TINYINT(1) NOT NULL DEFAULT 1,
            `CUSTOM_TITLE` VARCHAR(255) NOT NULL DEFAULT "",
            `CUSTOM_DESC` TEXT NULL,
            `EXTERNAL_SERVICE_ID` VARCHAR(128) NOT NULL DEFAULT "",
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uniq_ym_product` (`ID_PRODUCT`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `base_yandex_maps_appointments` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `EXTERNAL_APPOINTMENT_ID` VARCHAR(128) NOT NULL,
            `ID_ORDER` INT UNSIGNED NOT NULL,
            `STATUS` VARCHAR(32) NOT NULL DEFAULT "created",
            `PAYLOAD_JSON` TEXT NULL,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uniq_ym_ext_appt` (`EXTERNAL_APPOINTMENT_ID`),
            KEY `idx_ym_order` (`ID_ORDER`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS `base_yandex_maps_sync_log` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `KIND` VARCHAR(32) NOT NULL DEFAULT "sync",
            `OK` TINYINT(1) NOT NULL DEFAULT 1,
            `MESSAGE` VARCHAR(512) NOT NULL DEFAULT "",
            `META_JSON` TEXT NULL,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            KEY `idx_ym_log_created` (`CREATED_AT`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
};
