<?php
declare(strict_types=1);

/** Bind a MAX account to one window on an edge host. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_messages_accounts')) {
        return;
    }
    if (!Database::columnExists('base_messages_accounts', 'EDGE_HOST_ID')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_accounts`
             ADD COLUMN `EDGE_HOST_ID` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `STATUS`"
        );
    }
    if (!Database::columnExists('base_messages_accounts', 'SLOT')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_accounts`
             ADD COLUMN `SLOT` VARCHAR(32) NOT NULL DEFAULT '' AFTER `EDGE_HOST_ID`"
        );
    }
};
