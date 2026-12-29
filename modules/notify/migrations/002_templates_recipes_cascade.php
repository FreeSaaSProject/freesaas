<?php
declare(strict_types=1);

/**
 * Template library, recipe fields on rules, cascade runs.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_notify_templates` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `NAME` VARCHAR(255) NOT NULL DEFAULT '',
            `DESCR` VARCHAR(512) NOT NULL DEFAULT '',
            `ENABLED` TINYINT UNSIGNED NOT NULL DEFAULT 1,
            `TEXT_BOT` TEXT NULL,
            `TEXT_EMAIL` TEXT NULL,
            `TEXT_SMS` TEXT NULL,
            `SUBJECT` VARCHAR(255) NOT NULL DEFAULT '',
            `DTCREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DTUPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            INDEX (`ENABLED`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $add = static function (string $table, string $col, string $ddl) use ($pdo): void {
        if (!Database::columnExists($table, $col)) {
            $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN ' . $ddl);
        }
    };
    $add('base_notify_rules', 'RECIPE_ID', "`RECIPE_ID` VARCHAR(64) NOT NULL DEFAULT '' AFTER `NAME`");
    $add('base_notify_rules', 'TEMPLATE_ID', "`TEMPLATE_ID` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `TEMPLATE`");
    $add('base_notify_rules', 'ROLE', "`ROLE` VARCHAR(16) NOT NULL DEFAULT '' AFTER `KIND`");
    $add('base_notify_rules', 'PRIORITY', "`PRIORITY` INT NOT NULL DEFAULT 0 AFTER `ROLE`");
    $add('base_notify_rules', 'MATCH_JSON', "`MATCH_JSON` TEXT NULL AFTER `CONDITIONS_JSON`");
    $add('base_notify_rules', 'CASCADE_JSON', "`CASCADE_JSON` TEXT NULL AFTER `TARGETS_JSON`");
    $add('base_notify_rules', 'RECIPE_JSON', "`RECIPE_JSON` TEXT NULL AFTER `CASCADE_JSON`");

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_notify_cascade` (
            `ID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `RULE_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `EVENT` VARCHAR(64) NOT NULL DEFAULT '',
            `ENTITY` VARCHAR(32) NOT NULL DEFAULT '',
            `ENTITY_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `CLIENT_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `TASK_ID` INT UNSIGNED NOT NULL DEFAULT 0,
            `STEPS_JSON` TEXT NULL,
            `STEP_INDEX` INT UNSIGNED NOT NULL DEFAULT 0,
            `STATUS` VARCHAR(16) NOT NULL DEFAULT 'pending',
            `WAIT_SEC` INT UNSIGNED NOT NULL DEFAULT 900,
            `NEXT_TS` INT UNSIGNED NOT NULL DEFAULT 0,
            `TEXT` MEDIUMTEXT NULL,
            `DEDUPE_KEY` VARCHAR(191) NOT NULL DEFAULT '',
            `DTCREATE` INT UNSIGNED NOT NULL DEFAULT 0,
            `DTUPDATE` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`ID`),
            UNIQUE KEY `uq_dedupe` (`DEDUPE_KEY`),
            INDEX (`STATUS`, `NEXT_TS`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    Database::clearSchemaCache();
};
