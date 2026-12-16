<?php
declare(strict_types=1);

/** Webhook intake: sources (code + secret) and a request journal. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_intake_sources (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(64) NOT NULL DEFAULT '',
            name VARCHAR(255) NOT NULL DEFAULT '',
            secret VARCHAR(128) NOT NULL DEFAULT '',
            enabled TINYINT(1) NOT NULL DEFAULT 1,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY uq_intake_source_code (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_intake_requests (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            source_id INT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(16) NOT NULL DEFAULT 'new',
            payload_json MEDIUMTEXT NULL,
            deal_id INT UNSIGNED NOT NULL DEFAULT 0,
            client_id INT UNSIGNED NOT NULL DEFAULT 0,
            error VARCHAR(500) NOT NULL DEFAULT '',
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_intake_req_source (source_id, created_at),
            KEY idx_intake_req_status (status, created_at),
            KEY idx_intake_req_deal (deal_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
