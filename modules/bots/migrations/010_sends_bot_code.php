<?php
declare(strict_types=1);

/**
 * BOT_CODE on outbound queue: which registry bot (BotRegistry) sends the row.
 * Empty = legacy channel by BOT_SOURCE audience (staff|client).
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_telegram_sends')) {
        return;
    }
    if (!Database::columnExists('base_telegram_sends', 'BOT_CODE')) {
        $pdo->exec(
            'ALTER TABLE `base_telegram_sends`
             ADD COLUMN `BOT_CODE` VARCHAR(16) NULL DEFAULT NULL AFTER `PLATFORM`'
        );
        Database::clearSchemaCache();
    }
};
