<?php
declare(strict_types=1);

/**
 * Editorial byline names (locale-aware on posts; default on materials).
 */
return static function (PDO $pdo): void {
    $hasCol = static function (string $table, string $col) use ($pdo): bool {
        $st = $pdo->prepare(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $st->execute([$table, $col]);

        return (bool)$st->fetchColumn();
    };

    if (!$hasCol('base_social_materials', 'AUTHOR_NAME')) {
        $pdo->exec(
            'ALTER TABLE `base_social_materials`
             ADD COLUMN `AUTHOR_NAME` VARCHAR(255) NOT NULL DEFAULT \'\' AFTER `AUTHOR_ID`'
        );
    }
    if (!$hasCol('base_social_posts', 'AUTHOR_NAME')) {
        $pdo->exec(
            'ALTER TABLE `base_social_posts`
             ADD COLUMN `AUTHOR_NAME` VARCHAR(255) NOT NULL DEFAULT \'\' AFTER `TITLE`'
        );
    }
};
