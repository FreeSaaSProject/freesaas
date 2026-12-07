<?php
declare(strict_types=1);

/**
 * RM-11: period lock on reconciliations + account ACL + move revisions for rollback.
 */
return static function (PDO $pdo): void {
    $ensureCol = static function (PDO $pdo, string $table, string $col, string $ddl): void {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute([$table, $col]);
        if ((int)$st->fetchColumn() > 0) {
            return;
        }
        $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $col . '` ' . $ddl);
    };

    $ensureCol($pdo, 'base_account_reconciliations', 'PERIOD_LOCKED', 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0');
    $ensureCol($pdo, 'base_account_reconciliations', 'PERIOD_LOCKED_BY', 'INT UNSIGNED NOT NULL DEFAULT 0');
    $ensureCol($pdo, 'base_account_reconciliations', 'DT_PERIOD_LOCKED', 'INT UNSIGNED NOT NULL DEFAULT 0');

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_account_user_acl (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_ACCOUNT INT UNSIGNED NOT NULL DEFAULT 0,
            ID_USER INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_account_user (ID_ACCOUNT, ID_USER),
            KEY idx_acl_user (ID_USER)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_ledger_move_revisions (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_MOVE INT UNSIGNED NOT NULL DEFAULT 0,
            DT INT UNSIGNED NOT NULL DEFAULT 0,
            ID_USER INT UNSIGNED NOT NULL DEFAULT 0,
            ACTION VARCHAR(16) NOT NULL DEFAULT '',
            SNAPSHOT_JSON MEDIUMTEXT NULL,
            REVERTED TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            KEY idx_rev_move (ID_MOVE, ID),
            KEY idx_rev_dt (DT)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
