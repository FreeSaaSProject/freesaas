<?php
declare(strict_types=1);

/**
 * Per-attempt token usage reported by the runtime (Hermes / agent_host), including failed runs.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_task_usage (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            EMPLOYEE_ID INT UNSIGNED NOT NULL,
            TASK_ID INT UNSIGNED NOT NULL,
            ATTEMPT INT UNSIGNED NOT NULL DEFAULT 1,
            SESSION_ID VARCHAR(128) NOT NULL DEFAULT '',
            PROVIDER VARCHAR(64) NOT NULL DEFAULT '',
            MODEL VARCHAR(128) NOT NULL DEFAULT '',
            IDEMPOTENCY_KEY VARCHAR(191) NOT NULL,
            OUTCOME VARCHAR(32) NOT NULL DEFAULT 'unknown',
            ERROR_CLASS VARCHAR(64) NOT NULL DEFAULT '',
            ERROR_SUMMARY VARCHAR(255) NOT NULL DEFAULT '',
            API_CALLS INT UNSIGNED NOT NULL DEFAULT 0,
            API_CALLS_ERROR INT UNSIGNED NULL,
            INPUT_TOKENS INT UNSIGNED NOT NULL DEFAULT 0,
            OUTPUT_TOKENS INT UNSIGNED NOT NULL DEFAULT 0,
            CACHE_READ_TOKENS INT UNSIGNED NOT NULL DEFAULT 0,
            CACHE_WRITE_TOKENS INT UNSIGNED NOT NULL DEFAULT 0,
            REASONING_TOKENS INT UNSIGNED NOT NULL DEFAULT 0,
            SOURCE VARCHAR(32) NOT NULL DEFAULT '',
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_emp_task_idem (EMPLOYEE_ID, TASK_ID, IDEMPOTENCY_KEY),
            KEY idx_emp_created (EMPLOYEE_ID, CREATED_AT),
            KEY idx_task (TASK_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
