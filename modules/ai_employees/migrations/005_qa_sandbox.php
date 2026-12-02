<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_qa_sessions (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            EMPLOYEE_ID INT UNSIGNED NOT NULL,
            MANAGER_USER_ID INT UNSIGNED NOT NULL DEFAULT 0,
            CLIENT_ID INT UNSIGNED NOT NULL DEFAULT 0,
            STATUS VARCHAR(16) NOT NULL DEFAULT 'open',
            TITLE VARCHAR(255) NOT NULL DEFAULT '',
            SCORE TINYINT UNSIGNED NOT NULL DEFAULT 0,
            NOTES_MD MEDIUMTEXT NULL,
            STARTED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            FINISHED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            META_JSON MEDIUMTEXT NULL,
            PRIMARY KEY (ID),
            KEY idx_emp_status (EMPLOYEE_ID, STATUS),
            KEY idx_manager (MANAGER_USER_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_qa_messages (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            SESSION_ID INT UNSIGNED NOT NULL,
            ROLE VARCHAR(16) NOT NULL,
            BODY_MD MEDIUMTEXT NOT NULL,
            TASK_ID INT UNSIGNED NOT NULL DEFAULT 0,
            LATENCY_MS INT UNSIGNED NOT NULL DEFAULT 0,
            TOOL_LOG_JSON MEDIUMTEXT NULL,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_session (SESSION_ID, ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
