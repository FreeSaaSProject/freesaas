<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_saby_items (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            KIND VARCHAR(16) NOT NULL,
            EXTERNAL_ID VARCHAR(191) NOT NULL,
            HASH CHAR(40) NOT NULL DEFAULT '',
            COMMENT_ID INT UNSIGNED NOT NULL DEFAULT 0,
            ACTIVE TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            URL VARCHAR(512) NOT NULL DEFAULT '',
            DT_FIRST INT UNSIGNED NOT NULL DEFAULT 0,
            DT_SEEN INT UNSIGNED NOT NULL DEFAULT 0,
            DT_CLOSED INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_saby_item (KIND, EXTERNAL_ID),
            KEY idx_saby_active (ACTIVE),
            KEY idx_saby_comment (COMMENT_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
