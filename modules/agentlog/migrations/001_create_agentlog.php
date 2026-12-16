<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS `base_agentlog` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `created_at` DATETIME NOT NULL,
            `user_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `agent_label` VARCHAR(190) NOT NULL DEFAULT '',
            `op_id` VARCHAR(190) NOT NULL DEFAULT '',
            `method` VARCHAR(10) NOT NULL DEFAULT '',
            `path` VARCHAR(255) NOT NULL DEFAULT '',
            `side_effect` ENUM('read','write') NOT NULL DEFAULT 'read',
            `ok` TINYINT(1) NOT NULL DEFAULT 1,
            `error_code` VARCHAR(190) NOT NULL DEFAULT '',
            `meta_json` MEDIUMTEXT NULL,
            `duration_ms` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `idx_created` (`created_at`),
            KEY `idx_user_created` (`user_id`, `created_at`),
            KEY `idx_agent_created` (`agent_label`, `created_at`),
            KEY `idx_side_created` (`side_effect`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
