<?php
declare(strict_types=1);

/**
 * Personal projects: OWNER_USER_ID > 0 means the project belongs to that user alone (0 = shared staff project).
 * INSTRUCTIONS / MEMORY_ISOLATED are used by the assistant for chats kept in the project.
 */
return static function (PDO $pdo): void {
    $has = static function (string $col) use ($pdo): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $st->execute(['base_projects', $col]);

        return (int)$st->fetchColumn() > 0;
    };
    if (!$has('OWNER_USER_ID')) {
        $pdo->exec('ALTER TABLE base_projects ADD COLUMN OWNER_USER_ID INT UNSIGNED NOT NULL DEFAULT 0, ADD KEY idx_projects_owner (OWNER_USER_ID, STATUS)');
    }
    if (!$has('INSTRUCTIONS')) {
        $pdo->exec('ALTER TABLE base_projects ADD COLUMN INSTRUCTIONS TEXT NULL');
    }
    if (!$has('MEMORY_ISOLATED')) {
        $pdo->exec('ALTER TABLE base_projects ADD COLUMN MEMORY_ISOLATED TINYINT UNSIGNED NOT NULL DEFAULT 0');
    }
};
