<?php
declare(strict_types=1);

/**
 * Flags for finance P&L / balance (replace hardcoded move-type ids 25 / 33).
 * IS_EQUITY_CAP — capitalization / equity contributions (was id 25).
 * IS_ASSET_SALE — asset disposal income → invest_sale line (was id 33).
 */
return static function (PDO $pdo): void {
    foreach (
        [
            'IS_EQUITY_CAP' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
            'IS_ASSET_SALE' => 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0',
        ] as $col => $ddl
    ) {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute(['base_account_move_types', $col]);
        if ((int)$st->fetchColumn() > 0) {
            continue;
        }
        $pdo->exec('ALTER TABLE base_account_move_types ADD COLUMN `' . $col . '` ' . $ddl);
    }

    // Seed known likespa / oper ids when still unmarked.
    // Avoid '%Капитализац%' alone — it also matches «Декапитализация».
    $pdo->exec(
        'UPDATE base_account_move_types SET IS_EQUITY_CAP = 1
         WHERE IS_EQUITY_CAP = 0 AND (
             ID = 25
             OR NAME = \'Капитализация\'
             OR NAME LIKE \'Capitali%\'
         )'
    );
    $pdo->exec(
        'UPDATE base_account_move_types SET IS_ASSET_SALE = 1
         WHERE IS_ASSET_SALE = 0 AND (
             ID = 33
             OR NAME LIKE \'%продаж%актив%\'
             OR NAME LIKE \'%asset sale%\'
             OR NAME LIKE \'%sale of asset%\'
         )'
    );
};
