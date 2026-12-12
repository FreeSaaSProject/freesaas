<?php
declare(strict_types=1);

/**
 * Phone digits from club_workload_detail client.phones — local glue to CRM without extra 1C calls.
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $st->execute(['base_fullstats', 'CLIENT_PHONE']);
    if ($st->fetchColumn()) {
        return;
    }
    $pdo->exec(
        'ALTER TABLE base_fullstats
         ADD COLUMN CLIENT_PHONE VARCHAR(32) NOT NULL DEFAULT \'\' AFTER ID1C_USER,
         ADD KEY idx_client_phone (CLIENT_PHONE)'
    );
};
