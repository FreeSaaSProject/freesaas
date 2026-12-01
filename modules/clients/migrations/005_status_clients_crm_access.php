<?php
declare(strict_types=1);

/**
 * Role flag CLIENTS_CRM_ACCESS: business contacts (tel, mail) of clients for sales roles
 * (CRM manager, digital employee) without SUPERADMIN_ACCESS. Additive, idempotent.
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $st->execute(['base_admin_statuses', 'CLIENTS_CRM_ACCESS']);
    if ($st->fetchColumn()) {
        return;
    }
    $pdo->exec('ALTER TABLE base_admin_statuses ADD COLUMN `CLIENTS_CRM_ACCESS` TINYINT(1) NOT NULL DEFAULT 0');
};
