<?php
declare(strict_types=1);

/**
 * Abonement vs regular ticket flag on the types catalog (not per-visit).
 * 0 = unknown, 1 = abonement, 2 = regular visit ticket.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_fullstats_ticket_types')) {
        return;
    }
    $st = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $st->execute(['base_fullstats_ticket_types', 'IS_ABONEMENT']);
    if ($st->fetchColumn()) {
        return;
    }
    $pdo->exec(
        'ALTER TABLE base_fullstats_ticket_types
         ADD COLUMN IS_ABONEMENT TINYINT UNSIGNED NOT NULL DEFAULT 0
         AFTER IS_OASIS'
    );
};
