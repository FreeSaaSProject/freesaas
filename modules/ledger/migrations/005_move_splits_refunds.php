<?php
declare(strict_types=1);

/**
 * RM-01: DPS splits + refund flags.
 * base_account_move_splits — child lines when IS_SPLIT=1 (sum must equal parent SUMM).
 * Parent flags: IS_SPLIT, IS_REFUND, REFUND_OF_MOVE_ID, ID_PROCEDURE_TYPE, DT_LINKED_RECEIVE.
 */
return static function (PDO $pdo): void {
    foreach (
        [
            'IS_SPLIT' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
            'IS_REFUND' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
            'REFUND_OF_MOVE_ID' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'ID_PROCEDURE_TYPE' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'DT_LINKED_RECEIVE' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        ] as $col => $ddl
    ) {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute(['base_account_moves', $col]);
        if ((int)$st->fetchColumn() > 0) {
            continue;
        }
        $pdo->exec('ALTER TABLE base_account_moves ADD COLUMN `' . $col . '` ' . $ddl);
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_account_move_splits (
            ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
            ID_MOVE INT UNSIGNED NOT NULL DEFAULT 0,
            ID_TYPE INT UNSIGNED NOT NULL DEFAULT 0,
            ID_PROCEDURE_TYPE INT UNSIGNED NOT NULL DEFAULT 0,
            ID_SUPPLIER INT UNSIGNED NOT NULL DEFAULT 0,
            SUMM DOUBLE UNSIGNED NOT NULL DEFAULT 0,
            IS_REFUND TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
            DT_ACCRUAL_FROM INT UNSIGNED NOT NULL DEFAULT 0,
            DT_ACCRUAL_TO INT UNSIGNED NOT NULL DEFAULT 0,
            NOTE VARCHAR(500) NOT NULL DEFAULT '',
            PRIMARY KEY (ID),
            KEY idx_ams_move (ID_MOVE),
            KEY idx_ams_type (ID_TYPE)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    // Helpful indexes on parent flags (ignore if already present).
    foreach (
        [
            'idx_am_is_split' => 'IS_SPLIT',
            'idx_am_refund_of' => 'REFUND_OF_MOVE_ID',
        ] as $idx => $col
    ) {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
        );
        $st->execute(['base_account_moves', $idx]);
        if ((int)$st->fetchColumn() > 0) {
            continue;
        }
        $pdo->exec('ALTER TABLE base_account_moves ADD KEY `' . $idx . '` (`' . $col . '`)');
    }
};
