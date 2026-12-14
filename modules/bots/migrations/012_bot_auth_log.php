<?php
declare(strict_types=1);

/**
 * Short ring buffer for messenger link/auth attempts (staff + client).
 * Capped in BotAuthLogRepository — used only for on-call debugging.
 */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_bot_auth_log')) {
        return;
    }
    $pdo->exec(
        'CREATE TABLE `base_bot_auth_log` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `created_at` INT UNSIGNED NOT NULL,
            `audience` VARCHAR(16) NOT NULL DEFAULT \'\',
            `platform` VARCHAR(16) NOT NULL DEFAULT \'\',
            `bot_code` VARCHAR(16) NOT NULL DEFAULT \'\',
            `chat_id` VARCHAR(64) NOT NULL DEFAULT \'\',
            `outcome` VARCHAR(32) NOT NULL DEFAULT \'\',
            `phone` VARCHAR(16) NOT NULL DEFAULT \'\',
            `detail` VARCHAR(191) NOT NULL DEFAULT \'\',
            PRIMARY KEY (`id`),
            KEY `idx_bot_auth_log_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    Database::clearSchemaCache();
};
