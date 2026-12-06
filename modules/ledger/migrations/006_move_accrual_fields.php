<?php
declare(strict_types=1);

/**
 * RM-02: accrual spread fields on DPS (parent move).
 * Splits already have DT_ACCRUAL_FROM / DT_ACCRUAL_TO from 005.
 */
return static function (PDO $pdo): void {
    foreach (
        [
            'DT_ACCRUAL_START' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'DT_ACCRUAL_END' => 'INT UNSIGNED NOT NULL DEFAULT 0',
            'ACCRUAL_MONTHS' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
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
};
