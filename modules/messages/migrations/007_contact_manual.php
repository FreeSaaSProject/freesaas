<?php
declare(strict_types=1);

/** Owner-set contact binding: auto-match must not put an unbound chat back. */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_messages_chats') && !Database::columnExists('base_messages_chats', 'CONTACT_MANUAL')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_chats`
             ADD COLUMN `CONTACT_MANUAL` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `CONTACT_ID`"
        );
    }
    Database::clearSchemaCache();
};
