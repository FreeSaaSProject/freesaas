<?php
declare(strict_types=1);

/**
 * Additive index for the readiness attach (visit/procedure/order → operator shift of the day lookup).
 * Foreign table: not listed in modules/branches/module.json -> tables[].
 */
return static function (PDO $pdo): void {
    $exists = $pdo->query("SHOW TABLES LIKE 'base_workweeks'")->fetchColumn();
    if (!$exists) {
        return;
    }
    $has = $pdo->query("SHOW INDEX FROM base_workweeks WHERE Key_name = 'idx_base_workweeks_op_dt'")->fetchColumn();
    if ($has) {
        return;
    }
    $pdo->exec('ALTER TABLE base_workweeks ADD INDEX idx_base_workweeks_op_dt (ID_OPERATOR, DT)');
};
