<?php
declare(strict_types=1);

/** Per-staff shift planning horizon (days ahead that must have workweeks rows). */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_users')) {
        return;
    }
    if (!Database::columnExists('base_users', 'SHIFT_PLAN_HORIZON_DAYS')) {
        $pdo->exec(
            'ALTER TABLE `base_users`
             ADD COLUMN `SHIFT_PLAN_HORIZON_DAYS` INT UNSIGNED NOT NULL DEFAULT 0'
        );
    }
};
