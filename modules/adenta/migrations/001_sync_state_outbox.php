<?php
declare(strict_types=1);

/** Job cursors, outbound queue and the last Adenta web-script journal. Id map lives in import. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_adenta_sync_state (
            job VARCHAR(64) NOT NULL,
            cursor_value VARCHAR(255) NOT NULL DEFAULT '',
            last_run INT UNSIGNED NOT NULL DEFAULT 0,
            last_ok TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_error TEXT NULL,
            meta_json MEDIUMTEXT NULL,
            PRIMARY KEY (job)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_adenta_outbox (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            entity VARCHAR(32) NOT NULL DEFAULT '',
            local_id INT UNSIGNED NOT NULL DEFAULT 0,
            op VARCHAR(16) NOT NULL DEFAULT 'upsert',
            payload_json MEDIUMTEXT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            attempts INT UNSIGNED NOT NULL DEFAULT 0,
            last_error TEXT NULL,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_adenta_outbox_status (status, id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_adenta_journal (
            id TINYINT UNSIGNED NOT NULL,
            payload_json MEDIUMTEXT NULL,
            received_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
