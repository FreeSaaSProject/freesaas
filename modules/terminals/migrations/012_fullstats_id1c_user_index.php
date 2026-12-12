<?php
declare(strict_types=1);

/**
 * Speed ticket↔client↔procedure joins (onec-map visit list + BI).
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT 1 FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = ?
           AND INDEX_NAME = ?
         LIMIT 1'
    );
    $st->execute(['base_fullstats', 'idx_id1c_user']);
    if ((bool)$st->fetchColumn()) {
        return;
    }
    // Prefer INPLACE; fall back without ALGORITHM on older MySQL.
    try {
        $pdo->exec(
            'ALTER TABLE base_fullstats
             ADD INDEX idx_id1c_user (ID1C_USER),
             ALGORITHM=INPLACE, LOCK=NONE'
        );
    } catch (Throwable $e) {
        $pdo->exec('ALTER TABLE base_fullstats ADD INDEX idx_id1c_user (ID1C_USER)');
    }
};
