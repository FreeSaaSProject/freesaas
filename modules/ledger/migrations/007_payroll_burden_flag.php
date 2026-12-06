<?php
declare(strict_types=1);

/**
 * Employer payroll burden types (NDFL, pension/social contributions) for P&L directions.
 * Payout family stays FOT_KIND (bank/cash) — do not duplicate with another checkbox.
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $st->execute(['base_account_move_types', 'IS_PAYROLL_BURDEN']);
    if ((int)$st->fetchColumn() < 1) {
        $pdo->exec(
            'ALTER TABLE base_account_move_types
             ADD COLUMN `IS_PAYROLL_BURDEN` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0'
        );
    }

    // Seed known likespa / oper tax lines when still unmarked.
    $pdo->exec(
        "UPDATE base_account_move_types SET IS_PAYROLL_BURDEN = 1
         WHERE IS_PAYROLL_BURDEN = 0 AND (
             ID IN (7, 26)
             OR NAME LIKE '%НДФЛ%'
             OR NAME LIKE '%NDFL%'
             OR NAME LIKE '%PIT%'
             OR NAME LIKE '%ПФР%'
             OR NAME LIKE '%взнос%'
             OR NAME LIKE '%contribution%'
             OR NAME LIKE '%соцстрах%'
             OR NAME LIKE '%FICA%'
         )"
    );
};
