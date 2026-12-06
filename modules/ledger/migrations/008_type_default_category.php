<?php
declare(strict_types=1);

/**
 * Default P&L direction (procedure_type id) on move types.
 * New/empty moves inherit it; type save can push it onto all DPS of that type.
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $st->execute(['base_account_move_types', 'ID_PROCEDURE_TYPE']);
    if ((int)$st->fetchColumn() < 1) {
        $pdo->exec(
            'ALTER TABLE base_account_move_types
             ADD COLUMN `ID_PROCEDURE_TYPE` INT UNSIGNED NOT NULL DEFAULT 0'
        );
    }
};
