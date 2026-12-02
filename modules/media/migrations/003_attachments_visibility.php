<?php
declare(strict_types=1);

return static function (PDO $pdo): void {
    if (!Database::tableExists('base_media_attachments')) {
        return;
    }
    if (!Database::columnExists('base_media_attachments', 'VISIBILITY')) {
        $pdo->exec(
            'ALTER TABLE `base_media_attachments`
             ADD COLUMN `VISIBILITY` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `KIND`'
        );
    }
    if (!Database::columnExists('base_media_attachments', 'PUBLIC_TOKEN')) {
        $pdo->exec(
            'ALTER TABLE `base_media_attachments`
             ADD COLUMN `PUBLIC_TOKEN` CHAR(32) NULL DEFAULT NULL AFTER `VISIBILITY`'
        );
    }
    // Unique token when set (NULLs allowed multiple times in MySQL).
    $idx = $pdo->query(
        "SELECT COUNT(*) FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME = 'base_media_attachments'
           AND INDEX_NAME = 'uq_media_public_token'"
    );
    if ($idx !== false && (int)$idx->fetchColumn() === 0) {
        $pdo->exec(
            'ALTER TABLE `base_media_attachments`
             ADD UNIQUE KEY `uq_media_public_token` (`PUBLIC_TOKEN`)'
        );
    }
};
