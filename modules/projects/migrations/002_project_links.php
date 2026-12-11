<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS base_project_links (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            PROJECT_ID INT UNSIGNED NOT NULL,
            ENTITY_TYPE VARCHAR(48) NOT NULL,
            ENTITY_ID INT UNSIGNED NOT NULL,
            NOTE VARCHAR(255) NOT NULL DEFAULT '',
            CREATED_BY INT UNSIGNED NOT NULL DEFAULT 0,
            CREATED_AT DATETIME NOT NULL,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_pl_proj_ent (PROJECT_ID, ENTITY_TYPE, ENTITY_ID),
            KEY idx_pl_entity (ENTITY_TYPE, ENTITY_ID),
            KEY idx_pl_project (PROJECT_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
