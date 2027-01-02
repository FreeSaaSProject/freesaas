<?php
declare(strict_types=1);

/** Last employee wake per chat, so a burst of inbound lines does not spawn a task each time. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_messages_wakes` (
            `USER_ID` INT UNSIGNED NOT NULL,
            `CHAT_ID` INT UNSIGNED NOT NULL,
            `LAST_AT` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`USER_ID`, `CHAT_ID`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    Database::clearSchemaCache();
};
