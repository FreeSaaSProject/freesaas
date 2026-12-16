<?php
declare(strict_types=1);

/**
 * Meetings kind on base_events (KIND visit|meeting|block) + attendees table.
 * Additive: existing rows keep KIND='visit'; spa day/week queries are unchanged.
 */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_events') && !Database::columnExists('base_events', 'KIND')) {
        $pdo->exec("ALTER TABLE `base_events` ADD COLUMN `KIND` VARCHAR(16) NOT NULL DEFAULT 'visit'");
        $pdo->exec('ALTER TABLE `base_events` ADD KEY `idx_kind` (`KIND`)');
        // `block` is reserved: spa blocks are still identified by IS_BLOCK=1 (KIND stays 'visit').
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_event_attendees (
            event_id INT UNSIGNED NOT NULL,
            user_id INT UNSIGNED NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'pending',
            updated_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (event_id, user_id),
            KEY idx_att_user (user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
};
