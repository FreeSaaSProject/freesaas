<?php
declare(strict_types=1);

/** Forwarded messages keep a mark and the source name. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_messages_items')) {
        return;
    }
    if (!Database::columnExists('base_messages_items', 'FORWARDED')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_items`
             ADD COLUMN `FORWARDED` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `REPLY_TO`"
        );
    }
    if (!Database::columnExists('base_messages_items', 'FORWARD_FROM')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_items`
             ADD COLUMN `FORWARD_FROM` VARCHAR(190) NOT NULL DEFAULT '' AFTER `FORWARDED`"
        );
    }
    if (Database::tableExists('base_messages_chats') && !Database::columnExists('base_messages_chats', 'PHOTOS_AT')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_chats`
             ADD COLUMN `PHOTOS_AT` INT UNSIGNED NOT NULL DEFAULT 0"
        );
    }
    Database::clearSchemaCache();
};
