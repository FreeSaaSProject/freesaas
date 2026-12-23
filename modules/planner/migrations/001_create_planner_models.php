<?php
declare(strict_types=1);

/**
 * Saved interactive-planning drafts: one row per month and branch. BASE_JSON is the coefficient snapshot
 * the draft was built on, so a later change of history does not silently rewrite a saved model.
 * STATE_JSON holds the three scenarios, locks and the active scenario.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_planner_models (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            PERIOD_YM CHAR(7) NOT NULL DEFAULT '',
            ID_BRANCH INT UNSIGNED NOT NULL DEFAULT 0,
            PROFILE VARCHAR(16) NOT NULL DEFAULT 'services',
            BASE_KIND VARCHAR(16) NOT NULL DEFAULT 'r12',
            BASE_JSON MEDIUMTEXT NULL,
            STATE_JSON MEDIUMTEXT NULL,
            ID_USER INT UNSIGNED NOT NULL DEFAULT 0,
            DT_CREATE INT UNSIGNED NOT NULL DEFAULT 0,
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_planner_month (PERIOD_YM, ID_BRANCH)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
