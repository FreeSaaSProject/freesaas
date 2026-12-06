<?php
declare(strict_types=1);

/**
 * Acknowledge FOT allocation mismatch on a ledger move without changing sums/links.
 * Historical DPS that stay open after recon can be silenced in the bank inbox.
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $st->execute(['base_account_moves', 'FOT_ALLOC_ACK']);
    if ((int)$st->fetchColumn() > 0) {
        return;
    }
    $pdo->exec(
        'ALTER TABLE base_account_moves
         ADD COLUMN FOT_ALLOC_ACK TINYINT UNSIGNED NOT NULL DEFAULT 0
         COMMENT \'1 = FOT linked-sum mismatch accepted; skip bank inbox / badge\''
    );
};
