<?php
declare(strict_types=1);

/**
 * base_staff_plans.SOURCE: who owns PLAN_SUM — 'manual' (rates form) or 'budget' (budget income plan).
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $st->execute(['base_staff_plans', 'SOURCE']);
    if ($st->fetchColumn()) {
        return;
    }
    $pdo->exec("ALTER TABLE base_staff_plans ADD COLUMN SOURCE VARCHAR(16) NOT NULL DEFAULT 'manual'");
};
