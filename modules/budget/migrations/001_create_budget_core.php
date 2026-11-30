<?php
declare(strict_types=1);

/**
 * Budget core: articles over ledger move types, month plans per branch (percent or amount lines)
 * and the journal of replaced plan versions.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_budget_articles (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            CODE VARCHAR(32) NOT NULL DEFAULT '',
            NAME VARCHAR(160) NOT NULL DEFAULT '',
            KIND VARCHAR(16) NOT NULL DEFAULT 'opex',
            SECTION VARCHAR(16) NOT NULL DEFAULT 'fixed',
            BEHAVIOR VARCHAR(8) NOT NULL DEFAULT 'var',
            ID_TYPE INT UNSIGNED NOT NULL DEFAULT 0,
            FLAG_MKT TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            SCOPE VARCHAR(8) NOT NULL DEFAULT 'any',
            SORT INT NOT NULL DEFAULT 100,
            ENABLED TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_budget_article_code (CODE),
            KEY idx_budget_article_type (ID_TYPE)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_budget_plans (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            PERIOD_YM CHAR(7) NOT NULL DEFAULT '',
            ID_BRANCH INT UNSIGNED NOT NULL DEFAULT 0,
            VARIANT VARCHAR(16) NOT NULL DEFAULT '',
            TARGET_REVENUE DOUBLE NOT NULL DEFAULT 0,
            NOTE VARCHAR(255) NOT NULL DEFAULT '',
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_budget_plan_ym_branch (PERIOD_YM, ID_BRANCH)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_budget_plan_lines (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_PLAN INT UNSIGNED NOT NULL DEFAULT 0,
            ID_ARTICLE INT UNSIGNED NOT NULL DEFAULT 0,
            MODE VARCHAR(8) NOT NULL DEFAULT 'pct',
            PCT DOUBLE NOT NULL DEFAULT 0,
            AMOUNT DOUBLE NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_budget_plan_line (ID_PLAN, ID_ARTICLE),
            KEY idx_budget_plan_line_article (ID_ARTICLE)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_budget_plan_revisions (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            PERIOD_YM CHAR(7) NOT NULL DEFAULT '',
            ID_BRANCH INT UNSIGNED NOT NULL DEFAULT 0,
            DT INT UNSIGNED NOT NULL DEFAULT 0,
            ID_USER INT UNSIGNED NOT NULL DEFAULT 0,
            TARGET_REVENUE DOUBLE NOT NULL DEFAULT 0,
            LINES_JSON MEDIUMTEXT NULL,
            HAD_FLOWS TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            NOTE VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (ID),
            KEY idx_budget_rev_ym_branch_dt (PERIOD_YM, ID_BRANCH, DT)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
