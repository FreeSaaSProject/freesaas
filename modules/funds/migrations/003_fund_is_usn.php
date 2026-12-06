<?php
declare(strict_types=1);

/**
 * Explicit USN tax fund flag (replaces fragile NAME LIKE '%УСН%' matching).
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        "SELECT COUNT(*) FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'base_funds' AND COLUMN_NAME = 'IS_USN'"
    );
    $st->execute();
    if ((int)$st->fetchColumn() > 0) {
        return;
    }
    $pdo->exec('ALTER TABLE base_funds ADD COLUMN IS_USN TINYINT(1) UNSIGNED NOT NULL DEFAULT 0');
    // Best-effort seed for legacy rows previously matched by name substring.
    $pdo->exec("UPDATE base_funds SET IS_USN = 1 WHERE NAME LIKE '%УСН%' OR NAME LIKE '%USN%'");
};
