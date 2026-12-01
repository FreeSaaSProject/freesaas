<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_advisor_state` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `ITEM_ID` VARCHAR(120) NOT NULL,
            `STATE` VARCHAR(10) NOT NULL,
            `ID_USER` INT UNSIGNED NOT NULL DEFAULT 0,
            `UNTIL_TS` INT UNSIGNED NOT NULL DEFAULT 0,
            `NOTE` VARCHAR(255) NOT NULL DEFAULT '',
            `CREATED_BY` INT UNSIGNED NOT NULL DEFAULT 0,
            `CREATED_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_item_state_user` (`ITEM_ID`, `STATE`, `ID_USER`),
            KEY `idx_state_user` (`STATE`, `ID_USER`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
