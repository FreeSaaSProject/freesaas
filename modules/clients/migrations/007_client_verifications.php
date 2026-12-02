<?php
declare(strict_types=1);

/** Email-domain challenge codes to elevate trust_tier unverified → verified. */
return static function (PDO $pdo): void {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS base_client_verifications (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            client_id INT UNSIGNED NOT NULL,
            email VARCHAR(191) NOT NULL DEFAULT '',
            domain VARCHAR(191) NOT NULL DEFAULT '',
            code_hash CHAR(64) NOT NULL DEFAULT '',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at INT UNSIGNED NOT NULL DEFAULT 0,
            verified_at INT UNSIGNED NOT NULL DEFAULT 0,
            created_at INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY idx_cv_client (client_id),
            KEY idx_cv_pending (client_id, verified_at, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
};
