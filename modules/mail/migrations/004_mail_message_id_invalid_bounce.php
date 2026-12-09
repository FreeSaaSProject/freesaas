<?php
declare(strict_types=1);

/**
 * Store outbound Message-ID for DSN matching; permanent invalid-address blocklist.
 * STATUS_BOUNCED = 4 on base_mail_sends (no schema change for status enum — TINYINT).
 */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_mail_sends') && !Database::columnExists('base_mail_sends', 'MESSAGE_ID')) {
        $pdo->exec(
            "ALTER TABLE `base_mail_sends`
             ADD COLUMN `MESSAGE_ID` VARCHAR(255) NOT NULL DEFAULT '' AFTER `REPLY_TO`,
             ADD INDEX `idx_mail_sends_message_id` (`MESSAGE_ID`)"
        );
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_mail_invalid` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ADDR` VARCHAR(191) NOT NULL,
            `REASON` VARCHAR(64) NOT NULL DEFAULT '',
            `DETAIL` VARCHAR(512) NULL,
            `SEND_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `INBOUND_MSG_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `UPDATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            `CLEARED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_mail_invalid_addr` (`ADDR`),
            KEY `idx_mail_invalid_cleared` (`CLEARED_AT`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    Database::clearSchemaCache();
};
