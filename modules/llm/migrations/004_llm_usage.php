<?php
declare(strict_types=1);

/**
 * Tokens and money spent on LLM requests: one row per day, user, profile, model and calling module.
 * Never holds prompts or answers.
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_llm_usage (
        DAY DATE NOT NULL,
        ID_USER INT UNSIGNED NOT NULL DEFAULT 0,
        PROFILE VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        MODEL VARCHAR(100) NOT NULL,
        MODULE VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
        CALLS INT UNSIGNED NOT NULL DEFAULT 0,
        ERRORS INT UNSIGNED NOT NULL DEFAULT 0,
        TOK_IN BIGINT UNSIGNED NOT NULL DEFAULT 0,
        TOK_CACHED BIGINT UNSIGNED NOT NULL DEFAULT 0,
        TOK_OUT BIGINT UNSIGNED NOT NULL DEFAULT 0,
        COST DECIMAL(16,8) NOT NULL DEFAULT 0,
        MS BIGINT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (DAY, ID_USER, PROFILE, MODEL, MODULE)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
