<?php
declare(strict_types=1);

/** Client visit confirmation mark on calendar events. */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_events') && !Database::columnExists('base_events', 'CLIENT_CONFIRM')) {
        $pdo->exec(
            "ALTER TABLE `base_events`
             ADD COLUMN `CLIENT_CONFIRM` VARCHAR(16) NOT NULL DEFAULT '' AFTER `ENABLED`"
        );
    }
    Database::clearSchemaCache();
};
