<?php
declare(strict_types=1);

/**
 * Client portal passwords are now stored as password_hash() (argon2id/bcrypt), which does not
 * fit the legacy VARCHAR(64). Plaintext rows written by older versions still verify and are
 * rehashed on the next successful login.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_clients')) {
        return;
    }
    if (!Database::columnExists('base_clients', 'password')) {
        $pdo->exec(
            "ALTER TABLE base_clients
             ADD COLUMN password VARCHAR(255) NOT NULL DEFAULT ''
             AFTER mail"
        );
        return;
    }
    try {
        $st = $pdo->query(
            "SELECT CHARACTER_MAXIMUM_LENGTH AS len
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'base_clients'
               AND COLUMN_NAME = 'password'
             LIMIT 1"
        );
        $len = (int)($st ? $st->fetchColumn() : 0);
        if ($len > 0 && $len < 255) {
            $pdo->exec("ALTER TABLE base_clients MODIFY password VARCHAR(255) NOT NULL DEFAULT ''");
        }
    } catch (Throwable $e) {
        // ignore probe failures on hosts without information_schema access
    }
};
