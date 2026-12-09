<?php
declare(strict_types=1);

/**
 * Per-terminal /t lead override (seconds). 0 = use global terminals.lead_sec.
 */
return static function (PDO $pdo): void {
    $st = $pdo->query("SHOW TABLES LIKE 'base_terminals'");
    if ($st === false || $st->fetchColumn() === false) {
        return;
    }
    $check = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $check->execute(['base_terminals', 'LEAD_SEC']);
    if ($check->fetchColumn()) {
        return;
    }
    $pdo->exec(
        'ALTER TABLE base_terminals
         ADD COLUMN LEAD_SEC INT UNSIGNED NOT NULL DEFAULT 0
         COMMENT \'Floor /t lead override seconds; 0 = global lead_sec\''
    );
};
