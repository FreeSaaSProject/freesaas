<?php
declare(strict_types=1);

/**
 * Memory keeps itself up to date. A fact gets a place (general / project / minor) and a weight, OWNER_DT = the owner wrote or confirmed it,
 * CHECKED = compared with similar ones, WORDS = its lemmas for a search inside MySQL. FACTS_MESSAGE_ID = the last message read for facts.
 * Overviews are built from facts, one current row per project (0 = about the owner) and earlier versions.
 */
return static function (PDO $pdo): void {
    if (!Database::columnExists('base_mem_claims', 'PLACE')) {
        $pdo->exec("ALTER TABLE base_mem_claims
            ADD COLUMN PLACE VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER PROJECT_ID,
            ADD COLUMN WEIGHT TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER PLACE,
            ADD COLUMN CHECKED TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER WEIGHT,
            ADD COLUMN OWNER_DT INT UNSIGNED NOT NULL DEFAULT 0 AFTER CHECKED,
            ADD COLUMN WORDS TEXT NULL AFTER STATEMENT,
            ADD KEY idx_mem_claims_place (OWNER_USER_ID, PROJECT_ID, STATUS, VALID_FROM)");
        // Everything collected so far has been compared; accepted facts are the owner's word.
        $pdo->exec('UPDATE base_mem_claims SET CHECKED = 1');
        $pdo->exec("UPDATE base_mem_claims SET OWNER_DT = DT_UPDATE WHERE STATUS IN ('active', 'rejected')");
    }
    if (!Database::columnExists('base_mem_chats', 'FACTS_MESSAGE_ID')) {
        $pdo->exec('ALTER TABLE base_mem_chats ADD COLUMN FACTS_MESSAGE_ID BIGINT UNSIGNED NOT NULL DEFAULT 0');
    }
    if (Database::columnExists('base_mem_chats', 'DT_FACTS')) {
        $pdo->exec('UPDATE base_mem_chats c JOIN (SELECT m.CHAT_ID, MAX(m.ID) LAST_ID FROM base_mem_messages m JOIN base_mem_chats x ON x.ID = m.CHAT_ID AND x.DT_FACTS > 0 AND m.DT <= x.DT_FACTS GROUP BY m.CHAT_ID) r
            ON r.CHAT_ID = c.ID SET c.FACTS_MESSAGE_ID = r.LAST_ID');
        $pdo->exec('ALTER TABLE base_mem_chats DROP COLUMN DT_FACTS');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS base_mem_overviews (
        ID INT UNSIGNED NOT NULL AUTO_INCREMENT,
        OWNER_USER_ID INT UNSIGNED NOT NULL,
        PROJECT_ID INT UNSIGNED NOT NULL DEFAULT 0,
        STATUS VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'draft',
        HASH CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
        FULL_HASH CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
        LINES_JSON MEDIUMTEXT NOT NULL,
        CHANGES_JSON MEDIUMTEXT NULL,
        FACTS SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        MODEL VARCHAR(80) NOT NULL DEFAULT '',
        DT INT UNSIGNED NOT NULL DEFAULT 0,
        PRIMARY KEY (ID),
        KEY idx_mem_overviews_owner (OWNER_USER_ID, PROJECT_ID, STATUS, ID)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
};
