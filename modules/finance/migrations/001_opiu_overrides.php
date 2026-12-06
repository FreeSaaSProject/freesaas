<?php
declare(strict_types=1);

/**
 * RM-02: manual P&L line overrides (shown with a badge in the report).
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_opiu_overrides (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_BRANCH INT NOT NULL DEFAULT 0,
            YM CHAR(7) NOT NULL DEFAULT '',
            LINE_KEY VARCHAR(64) NOT NULL DEFAULT '',
            ID_TYPE INT UNSIGNED NOT NULL DEFAULT 0,
            SUMM DOUBLE NOT NULL DEFAULT 0,
            NOTE VARCHAR(500) NOT NULL DEFAULT '',
            ID_USER INT UNSIGNED NOT NULL DEFAULT 0,
            DT_CREATE INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_opiu_ov_ym_branch (YM, ID_BRANCH),
            KEY idx_opiu_ov_line (LINE_KEY, YM)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
