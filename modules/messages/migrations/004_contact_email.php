<?php
declare(strict_types=1);

/** Email on a personal contact, used to suggest the same person across channels. */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_messages_contacts')) {
        return;
    }
    if (!Database::columnExists('base_messages_contacts', 'EMAIL')) {
        $pdo->exec(
            "ALTER TABLE `base_messages_contacts`
             ADD COLUMN `EMAIL` VARCHAR(190) NOT NULL DEFAULT '' AFTER `PHONE`"
        );
    }
};
