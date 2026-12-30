<?php
declare(strict_types=1);

/** Per-account ingest mode and an explicit connected flag on each chat. */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_messages_accounts') && !Database::columnExists('base_messages_accounts', 'INGEST_MODE')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_accounts`
             ADD COLUMN `INGEST_MODE` VARCHAR(16) NOT NULL DEFAULT 'all' AFTER `STATUS`"
        );
    }
    if (Database::tableExists('base_messages_chats') && !Database::columnExists('base_messages_chats', 'CONNECTED')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_chats`
             ADD COLUMN `CONNECTED` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `CONTACT_ID`"
        );
    }
    Database::clearSchemaCache();
};
