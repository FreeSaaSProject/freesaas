<?php
declare(strict_types=1);

/**
 * SHA256: one stored original serves several rows of the same author. VISIBILITY = 2: owner only.
 * MIME: types of office documents are longer than 64 characters.
 */
return static function (PDO $pdo): void {
    if (!Database::tableExists('base_media_attachments')) {
        return;
    }
    $pdo->exec("ALTER TABLE `base_media_attachments` MODIFY COLUMN `MIME` VARCHAR(127) NOT NULL DEFAULT ''");
    if (!Database::columnExists('base_media_attachments', 'SHA256')) {
        $pdo->exec("ALTER TABLE `base_media_attachments`
            ADD COLUMN `SHA256` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER `BYTES`,
            ADD KEY `idx_media_sha` (`ID_AUTHOR`, `SHA256`)");
    }
};
