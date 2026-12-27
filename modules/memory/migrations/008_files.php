<?php
declare(strict_types=1);

/** What is inside files of chats: text of documents and a short description of pictures, for the search and for later answers. */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_mem_files (
        ATTACHMENT_ID INT UNSIGNED NOT NULL,
        OWNER_USER_ID INT UNSIGNED NOT NULL,
        MESSAGE_ID BIGINT UNSIGNED NOT NULL,
        STATUS VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'new',
        PAGES SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        ABOUT TEXT NULL,
        TEXT_JSON MEDIUMTEXT NULL,
        DT INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (ATTACHMENT_ID),
        KEY idx_mem_files_message (OWNER_USER_ID, MESSAGE_ID),
        KEY idx_mem_files_status (STATUS, DT)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
