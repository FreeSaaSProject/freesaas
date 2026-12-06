<?php
declare(strict_types=1);

/**
 * Rename P&L direction column ID_CATEGORY → ID_PROCEDURE_TYPE
 * (avoids confusion with DPS move types / catalog categories).
 * Idempotent for DBs that already have the new name (fresh 005/008).
 */
return static function (PDO $pdo): void {
    $rename = static function (string $table) use ($pdo): void {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute([$table, 'ID_PROCEDURE_TYPE']);
        if ((int)$st->fetchColumn() > 0) {
            // Drop legacy name if both somehow exist.
            $st->execute([$table, 'ID_CATEGORY']);
            if ((int)$st->fetchColumn() > 0) {
                $pdo->exec('ALTER TABLE `' . $table . '` DROP COLUMN `ID_CATEGORY`');
            }
            return;
        }
        $st->execute([$table, 'ID_CATEGORY']);
        if ((int)$st->fetchColumn() < 1) {
            // Neither column — add the correct one.
            $pdo->exec(
                'ALTER TABLE `' . $table . '`
                 ADD COLUMN `ID_PROCEDURE_TYPE` INT UNSIGNED NOT NULL DEFAULT 0'
            );
            return;
        }
        $pdo->exec(
            'ALTER TABLE `' . $table . '`
             CHANGE COLUMN `ID_CATEGORY` `ID_PROCEDURE_TYPE` INT UNSIGNED NOT NULL DEFAULT 0'
        );
    };

    foreach (['base_account_moves', 'base_account_move_splits', 'base_account_move_types'] as $table) {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $st->execute([$table]);
        if ((int)$st->fetchColumn() < 1) {
            continue;
        }
        $rename($table);
    }
};
