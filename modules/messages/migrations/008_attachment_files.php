<?php
declare(strict_types=1);

/** Photo files of a message: source id and the stored media row. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_messages_attachments')) {
        return;
    }
    if (!Database::columnExists('base_messages_attachments', 'EXT_ID')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_attachments`
             ADD COLUMN `EXT_ID` VARCHAR(128) NOT NULL DEFAULT '' AFTER `MESSAGE_ID`"
        );
    }
    if (!Database::columnExists('base_messages_attachments', 'MEDIA_ID')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_attachments`
             ADD COLUMN `MEDIA_ID` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `SIZE`"
        );
    }
    Database::clearSchemaCache();
};
