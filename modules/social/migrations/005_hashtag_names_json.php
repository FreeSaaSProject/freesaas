<?php
declare(strict_types=1);

/**
 * Localized display names for hashtags (ru/en/…); NAME stays the default/fallback label.
 */
return static function (PDO $pdo): void {
    $st = $pdo->prepare(
        'SELECT 1 FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
    );
    $st->execute(['base_social_hashtags', 'NAMES_JSON']);
    if ($st->fetchColumn()) {
        return;
    }
    $pdo->exec(
        'ALTER TABLE `base_social_hashtags`
         ADD COLUMN `NAMES_JSON` TEXT NULL AFTER `NAME`'
    );
};
