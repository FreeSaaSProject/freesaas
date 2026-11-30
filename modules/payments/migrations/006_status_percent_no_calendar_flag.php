<?php
declare(strict_types=1);

/**
 * Role flag: monthly «% МЕСЯЦ» from procedures without workweek shifts (e.g. freelance admins).
 * PAY_DAILY may stay on for cash requests; day accruals and minimum pay are skipped for flagged roles.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_admin_statuses')) {
        return;
    }
    if (!Database::columnExists('base_admin_statuses', 'PAY_MONTHLY_NO_CALENDAR')) {
        $pdo->exec(
            'ALTER TABLE `base_admin_statuses`
             ADD COLUMN `PAY_MONTHLY_NO_CALENDAR` TINYINT(1) NOT NULL DEFAULT 0'
        );
        Database::clearSchemaCache();
    }
};
