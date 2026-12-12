<?php
declare(strict_types=1);

/**
 * Durable 1C ticket (ID1C_USER) ↔ CRM client map for analytics.
 * Separate from ephemeral base_client_onec_bindings (floor TTL).
 * Fullstats day reload never touches this table.
 */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_client_onec_map (
            onec_id VARCHAR(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
            client_id INT UNSIGNED NOT NULL,
            first_seen INT UNSIGNED NOT NULL DEFAULT 0,
            last_seen INT UNSIGNED NOT NULL DEFAULT 0,
            source VARCHAR(32) NOT NULL DEFAULT '',
            PRIMARY KEY (onec_id),
            KEY idx_client_id (client_id),
            KEY idx_last_seen (last_seen)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $st = $pdo->prepare(
        'SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
    );
    $st->execute(['base_client_onec_bindings']);
    if (!(bool)$st->fetchColumn()) {
        return;
    }

    // Seed from any known floor bindings (including expired rows still present).
    $now = time();
    $pdo->exec(
        "INSERT INTO base_client_onec_map (onec_id, client_id, first_seen, last_seen, source)
         SELECT b.onec_id, b.client_id,
                IF(b.updated_at > 0, b.updated_at, {$now}),
                IF(b.updated_at > 0, b.updated_at, {$now}),
                'bindings_seed'
         FROM base_client_onec_bindings b
         WHERE b.onec_id <> '' AND b.client_id > 0
         ON DUPLICATE KEY UPDATE
           last_seen = GREATEST(base_client_onec_map.last_seen, VALUES(last_seen)),
           client_id = IF(VALUES(last_seen) >= base_client_onec_map.last_seen, VALUES(client_id), base_client_onec_map.client_id)"
    );
};
