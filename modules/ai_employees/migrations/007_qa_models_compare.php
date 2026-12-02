<?php
declare(strict_types=1);

/**
 * QA comparative LLM testing: employee inference defaults, QA series budget,
 * session SERIES_ID, usage cost / requested model columns.
 */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_ai_employees') && !Database::columnExists('base_ai_employees', 'INFERENCE_JSON')) {
        $pdo->exec(
            'ALTER TABLE base_ai_employees
             ADD COLUMN INFERENCE_JSON MEDIUMTEXT NULL AFTER RUNTIME_META_JSON'
        );
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ai_emp_qa_series (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            EMPLOYEE_ID INT UNSIGNED NOT NULL,
            MANAGER_USER_ID INT UNSIGNED NOT NULL DEFAULT 0,
            CLIENT_ID INT UNSIGNED NOT NULL DEFAULT 0,
            TITLE VARCHAR(255) NOT NULL DEFAULT '',
            STATUS VARCHAR(16) NOT NULL DEFAULT 'open',
            BUDGET_USD DECIMAL(12,6) NOT NULL DEFAULT 0,
            SPENT_USD DECIMAL(12,6) NOT NULL DEFAULT 0,
            RESERVED_USD DECIMAL(12,6) NOT NULL DEFAULT 0,
            SNAPSHOT_JSON MEDIUMTEXT NULL,
            CREATED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            FINISHED_AT INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_emp_status (EMPLOYEE_ID, STATUS),
            KEY idx_manager (MANAGER_USER_ID)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    if (Database::tableExists('base_ai_emp_qa_sessions') && !Database::columnExists('base_ai_emp_qa_sessions', 'SERIES_ID')) {
        $pdo->exec(
            'ALTER TABLE base_ai_emp_qa_sessions
             ADD COLUMN SERIES_ID INT UNSIGNED NOT NULL DEFAULT 0 AFTER EMPLOYEE_ID,
             ADD KEY idx_series (SERIES_ID)'
        );
    }

    if (Database::tableExists('base_ai_emp_task_usage')) {
        $cols = [
            'COST_USD' => 'DECIMAL(12,6) NULL AFTER REASONING_TOKENS',
            'COST_STATUS' => "VARCHAR(32) NOT NULL DEFAULT '' AFTER COST_USD",
            'COST_SOURCE' => "VARCHAR(64) NOT NULL DEFAULT '' AFTER COST_STATUS",
            'REQUESTED_PROVIDER' => "VARCHAR(64) NOT NULL DEFAULT '' AFTER MODEL",
            'REQUESTED_MODEL' => "VARCHAR(128) NOT NULL DEFAULT '' AFTER REQUESTED_PROVIDER",
        ];
        foreach ($cols as $name => $ddl) {
            if (!Database::columnExists('base_ai_emp_task_usage', $name)) {
                $pdo->exec('ALTER TABLE base_ai_emp_task_usage ADD COLUMN ' . $name . ' ' . $ddl);
            }
        }
    }
};
