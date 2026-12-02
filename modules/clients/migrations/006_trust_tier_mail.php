<?php
declare(strict_types=1);

/**
 * Messenger/CRM trust: unverified inbound leads stay enabled=1 but trust_tier=unverified.
 * Widen mail for corporate addresses.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_clients')) {
        return;
    }
    if (!Database::columnExists('base_clients', 'trust_tier')) {
        $pdo->exec(
            "ALTER TABLE base_clients
             ADD COLUMN trust_tier VARCHAR(16) NOT NULL DEFAULT 'verified'
             AFTER enabled"
        );
        $pdo->exec('CREATE INDEX idx_clients_trust ON base_clients (trust_tier)');
    }
    // Legacy VARCHAR(64) is too short for many corporate emails.
    try {
        $st = $pdo->query(
            "SELECT CHARACTER_MAXIMUM_LENGTH AS len
             FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'base_clients'
               AND COLUMN_NAME = 'mail'
             LIMIT 1"
        );
        $len = (int)($st ? $st->fetchColumn() : 0);
        if ($len > 0 && $len < 191) {
            $pdo->exec("ALTER TABLE base_clients MODIFY mail VARCHAR(191) NOT NULL DEFAULT ''");
        }
    } catch (Throwable $e) {
        // ignore probe failures on hosts without information_schema access
    }
};
