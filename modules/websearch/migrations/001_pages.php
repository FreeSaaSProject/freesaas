<?php
declare(strict_types=1);

/** Addresses the user may open (found by search or linked) with a short-lived copy of the text. Purged after a week. */
return static function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_web_pages (
        OWNER_USER_ID INT UNSIGNED NOT NULL,
        URL_HASH CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        URL VARCHAR(2048) NOT NULL,
        TITLE VARCHAR(300) NOT NULL DEFAULT '',
        BODY MEDIUMTEXT NULL,
        DT_SEEN INT UNSIGNED NOT NULL DEFAULT 0,
        DT_FETCH INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (OWNER_USER_ID, URL_HASH),
        KEY idx_web_pages_seen (DT_SEEN)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
