<?php
declare(strict_types=1);

/**
 * Cheap schema step for fullstats normalization.
 *
 * Only CREATE the types catalog (instant). Do NOT ALTER base_fullstats here —
 * ADD COLUMN/INDEX on ~1GB tables times out in UI schema LongJob (~25s).
 * Visit columns + indexes + data backfill: LongJob terminals.fullstats_normalize
 * (FullstatsNormalize::ensureVisitColumns). Migration 008 finalizes DROP when ready.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_fullstats_ticket_types (
            ID MEDIUMINT UNSIGNED NOT NULL AUTO_INCREMENT,
            TICKET_TYPE VARCHAR(255) NOT NULL DEFAULT '',
            TITLE_SAMPLE VARCHAR(255) NOT NULL DEFAULT '',
            ID_TYPE TINYINT UNSIGNED NOT NULL DEFAULT 0,
            IS_LIMITED TINYINT UNSIGNED NOT NULL DEFAULT 0,
            IS_PAYER TINYINT UNSIGNED NOT NULL DEFAULT 0,
            IS_OASIS TINYINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ID),
            UNIQUE KEY uq_ticket_type (TICKET_TYPE)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
