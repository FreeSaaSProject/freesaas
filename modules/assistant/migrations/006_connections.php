<?php
declare(strict_types=1);

/** Other FreeSaaS installations a user has connected to the assistant. */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_assistant_connections (
        ID INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        ID_USER INT UNSIGNED NOT NULL,
        CODE VARCHAR(32) CHARACTER SET ascii NOT NULL,
        HOST VARCHAR(190) NOT NULL,
        TITLE VARCHAR(120) NOT NULL DEFAULT '',
        STATUS VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'ok',
        ACCESS_TOKEN TEXT NULL,
        REFRESH_TOKEN TEXT NULL,
        ACCESS_UNTIL INT UNSIGNED NOT NULL DEFAULT 0,
        PROJECTS VARCHAR(255) NOT NULL DEFAULT '',
        INFO_JSON MEDIUMTEXT NULL,
        TOOLS MEDIUMBLOB NULL,
        HINTS_JSON MEDIUMTEXT NULL,
        DT_TOOLS INT UNSIGNED NOT NULL DEFAULT 0,
        DT_CREATE INT UNSIGNED NOT NULL,
        UNIQUE KEY u_host (ID_USER, HOST),
        UNIQUE KEY u_code (ID_USER, CODE)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
