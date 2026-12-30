<?php
declare(strict_types=1);

/** Phone from a channel lookup, so a later search can find the same person. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_messages_contacts')) {
        return;
    }
    if (!Database::columnExists('base_messages_contacts', 'PHONE')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_contacts`
             ADD COLUMN `PHONE` VARCHAR(32) NOT NULL DEFAULT '' AFTER `NAME`"
        );
    }
};
