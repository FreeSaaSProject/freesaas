<?php
declare(strict_types=1);

/**
 * Cascade runs remember the recipient, buttons and channel texts, so later steps repeat the first one exactly.
 * Rules created by packs and by the ini migrator get a stable id: their names are now free to edit.
 */
return static function (PDO $pdo): void {
    if (!Database::columnExists('base_notify_cascade', 'OPTS_JSON')) {
        $pdo->exec('ALTER TABLE `base_notify_cascade` ADD COLUMN `OPTS_JSON` MEDIUMTEXT NULL AFTER `TEXT`');
    }
    if (Database::columnExists('base_notify_rules', 'RECIPE_ID')) {
        $pdo->exec("UPDATE `base_notify_rules` SET `RECIPE_ID` = LEFT(`NAME`, 64) WHERE `RECIPE_ID` = '' AND `NAME` LIKE 'legacy %'");
        $pdo->exec("UPDATE `base_notify_rules` SET `RECIPE_ID` = LEFT(SUBSTRING(`NAME`, 8), 64) WHERE `RECIPE_ID` = '' AND `NAME` LIKE 'preset %'");
    }
    Database::clearSchemaCache();
};
