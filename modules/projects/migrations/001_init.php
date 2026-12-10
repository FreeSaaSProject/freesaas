<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS base_projects (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            CODE VARCHAR(80) NOT NULL,
            NAME VARCHAR(190) NOT NULL,
            ALIASES_JSON TEXT NULL,
            DESCRIPTION TEXT NULL,
            PARENT_ID INT UNSIGNED NOT NULL DEFAULT 0,
            STATUS VARCHAR(24) NOT NULL DEFAULT 'active',
            MANAGER_USER_ID INT UNSIGNED NOT NULL DEFAULT 0,
            START_DATE DATE NULL,
            PLANNED_END_DATE DATE NULL,
            ACTUAL_END_DATE DATE NULL,
            CREATED_BY INT UNSIGNED NOT NULL DEFAULT 0,
            CREATED_AT DATETIME NOT NULL,
            UPDATED_AT DATETIME NOT NULL,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_projects_code (CODE),
            KEY idx_projects_status (STATUS),
            KEY idx_projects_manager (MANAGER_USER_ID),
            KEY idx_projects_parent (PARENT_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS base_project_members (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            PROJECT_ID INT UNSIGNED NOT NULL,
            USER_ID INT UNSIGNED NOT NULL DEFAULT 0,
            AI_EMPLOYEE_ID INT UNSIGNED NOT NULL DEFAULT 0,
            ROLE VARCHAR(24) NOT NULL DEFAULT 'member',
            STATUS VARCHAR(16) NOT NULL DEFAULT 'active',
            STARTED_AT DATETIME NOT NULL,
            ENDED_AT DATETIME NULL,
            CREATED_BY INT UNSIGNED NOT NULL DEFAULT 0,
            CREATED_AT DATETIME NOT NULL,
            UPDATED_AT DATETIME NOT NULL,
            PRIMARY KEY (ID),
            KEY idx_pm_project_status (PROJECT_ID, STATUS),
            KEY idx_pm_user_status (USER_ID, STATUS),
            KEY idx_pm_ai_emp (AI_EMPLOYEE_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
};
