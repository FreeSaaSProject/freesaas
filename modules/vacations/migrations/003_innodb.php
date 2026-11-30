<?php
declare(strict_types=1);

/**
 * Legacy (oper) base_vacations is MyISAM: no transactions, table-level locks.
 * Convert to InnoDB so multi-step writes can be rolled back. Idempotent.
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
    );
    $st->execute(['base_vacations']);
    $engine = $st->fetchColumn();
    if ($engine === false || strcasecmp((string)$engine, 'InnoDB') === 0) {
        return;
    }
    $pdo->exec('ALTER TABLE base_vacations ENGINE=InnoDB');
};
