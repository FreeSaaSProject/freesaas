<?php
declare(strict_types=1);

/**
 * ROTATED_AT: set when a refresh token is exchanged for a new pair, so a later replay of the old
 * refresh token can be told apart from an explicit revoke (refresh-token reuse detection).
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    $st = $pdo->query("SHOW COLUMNS FROM `base_oauth_tokens` LIKE 'ROTATED_AT'");
    if ($st && $st->fetch(PDO::FETCH_ASSOC)) {
        return;
    }
    $pdo->exec('ALTER TABLE `base_oauth_tokens` ADD COLUMN ROTATED_AT INT UNSIGNED NOT NULL DEFAULT 0 AFTER REVOKED_AT');
};
