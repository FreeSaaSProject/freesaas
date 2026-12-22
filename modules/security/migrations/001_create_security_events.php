<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_security_events` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `created_at` DATETIME NOT NULL,
            `type` VARCHAR(64) NOT NULL,
            `severity` ENUM('info','warn','alert') NOT NULL DEFAULT 'info',
            `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `ip` VARCHAR(45) NOT NULL DEFAULT '',
            `subject` VARCHAR(190) NOT NULL DEFAULT '',
            `data_json` TEXT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_created` (`created_at`),
            KEY `idx_type_created` (`type`, `created_at`),
            KEY `idx_user_created` (`user_id`, `created_at`),
            KEY `idx_sev_created` (`severity`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
