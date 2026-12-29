<?php
declare(strict_types=1);

/** SMS queue. STATUS: 1 pending, 2 sent, 3 error, 100 skipped. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_sms_sends` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `DTCREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DTSEND` INT UNSIGNED NOT NULL DEFAULT 0,
            `STATUS` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            `PHONE` VARCHAR(32) NOT NULL DEFAULT '',
            `TEXT` TEXT NULL,
            `PROVIDER` VARCHAR(32) NOT NULL DEFAULT '',
            `PROVIDER_MSG_ID` VARCHAR(72) NOT NULL DEFAULT '',
            `ERROR` VARCHAR(512) NULL,
            `DEDUPE_KEY` VARCHAR(64) NULL,
            `CLIENT_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            INDEX (`STATUS`, `DTSEND`),
            INDEX (`PHONE`),
            INDEX (`DEDUPE_KEY`),
            INDEX (`CLIENT_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    Database::clearSchemaCache();
};
