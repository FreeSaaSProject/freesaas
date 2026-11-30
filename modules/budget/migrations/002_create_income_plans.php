<?php
declare(strict_types=1);

/**
 * Income planning: month plans (source of truth) and their week grains per branch level, one line per metric
 * (`services`, `leads`, `sg:{user}:{good}`, …).
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_budget_income_plans (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            GRAIN VARCHAR(8) NOT NULL DEFAULT 'month',
            PERIOD_YM CHAR(7) NOT NULL DEFAULT '',
            WEEK_START DATE NOT NULL DEFAULT '1000-01-01',
            ID_BRANCH INT UNSIGNED NOT NULL DEFAULT 0,
            NOTE TEXT NULL,
            DT_UPDATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_budget_income_grain (GRAIN, PERIOD_YM, WEEK_START, ID_BRANCH),
            KEY idx_budget_income_ym (PERIOD_YM, ID_BRANCH)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $col = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $col->execute(['base_budget_income_plans', 'ID_BRANCH']);
    if ((int)$col->fetchColumn() === 0) {
        $pdo->exec('ALTER TABLE base_budget_income_plans ADD COLUMN ID_BRANCH INT UNSIGNED NOT NULL DEFAULT 0 AFTER WEEK_START');
        $pdo->exec('ALTER TABLE base_budget_income_plans DROP INDEX uq_budget_income_grain');
        $pdo->exec('ALTER TABLE base_budget_income_plans ADD UNIQUE KEY uq_budget_income_grain (GRAIN, PERIOD_YM, WEEK_START, ID_BRANCH)');
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_budget_income_plan_lines (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_PLAN INT UNSIGNED NOT NULL DEFAULT 0,
            METRIC_ID VARCHAR(64) NOT NULL DEFAULT '',
            PLAN_VALUE DOUBLE NOT NULL DEFAULT 0,
            PLAN_COUNT DOUBLE NOT NULL DEFAULT 0,
            PLAN_AMOUNT DOUBLE NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_budget_income_metric (ID_PLAN, METRIC_ID),
            KEY idx_budget_income_lines (ID_PLAN)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
