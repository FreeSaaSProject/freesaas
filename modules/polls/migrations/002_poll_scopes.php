<?php
declare(strict_types=1);

/**
 * Bind root poll templates to CRM companies / projects.
 * No rows for a poll = general template (visible in every picker context).
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_poll_scopes (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            POLL_ID INT UNSIGNED NOT NULL,
            SCOPE_TYPE VARCHAR(16) NOT NULL,
            SCOPE_ID INT UNSIGNED NOT NULL,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            CREATED_BY INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_poll_scope (POLL_ID, SCOPE_TYPE, SCOPE_ID),
            KEY idx_poll_scopes_poll (POLL_ID),
            KEY idx_poll_scopes_scope (SCOPE_TYPE, SCOPE_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
