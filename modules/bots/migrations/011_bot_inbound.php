<?php
declare(strict_types=1);

/**
 * Thin inbound messenger journal for ClientContext + manager handoff threads.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_bot_inbound` (
            `ID` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `PLATFORM` VARCHAR(16) NOT NULL DEFAULT '',
            `BOT_CODE` VARCHAR(32) NOT NULL DEFAULT '',
            `CHAT_ID` VARCHAR(64) NOT NULL DEFAULT '',
            `CLIENT_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `NEWS_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `DIRECTION` VARCHAR(8) NOT NULL DEFAULT 'in',
            `TEXT` MEDIUMTEXT NULL,
            `EXTERNAL_MID` VARCHAR(128) NOT NULL DEFAULT '',
            `DTCREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            KEY `idx_bot_inbound_client_dt` (`CLIENT_ID`, `DTCREATE`),
            KEY `idx_bot_inbound_news` (`NEWS_ID`),
            KEY `idx_bot_inbound_ext` (`PLATFORM`, `EXTERNAL_MID`(64))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
