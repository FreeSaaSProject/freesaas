<?php
declare(strict_types=1);

/**
 * Optional timed interval + parallel policy for TYPE=2 my-tasks.
 * DT_STARTLINE already exists; TIME_SEC=0 means deadline-only (gcal packing fallback).
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_news')) {
        return;
    }
    if (!Database::columnExists('base_news', 'TIME_SEC')) {
        $pdo->exec(
            'ALTER TABLE `base_news`
             ADD COLUMN `TIME_SEC` INT UNSIGNED NOT NULL DEFAULT 0
             AFTER `DT_STARTLINE`'
        );
    }
    if (!Database::columnExists('base_news', 'ALLOW_PARALLEL')) {
        $pdo->exec(
            'ALTER TABLE `base_news`
             ADD COLUMN `ALLOW_PARALLEL` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1
             AFTER `TIME_SEC`'
        );
    }
};
