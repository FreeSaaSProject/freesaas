<?php
declare(strict_types=1);

/** Writes made over MCP with a key: a repeat after a broken connection returns the first result. */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_llm_mcp_writes (
        KEY_HASH CHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
        CALL_HASH CHAR(64) CHARACTER SET ascii NOT NULL,
        ID_USER INT UNSIGNED NOT NULL,
        RESULT_JSON MEDIUMTEXT NULL,
        DT INT UNSIGNED NOT NULL,
        KEY k_dt (DT)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
