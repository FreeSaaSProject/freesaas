<?php
declare(strict_types=1);

/**
 * Facts wait for the owner's decision. HASH (words of the statement) keeps repeats and refused facts from coming back,
 * CONFLICT_ID points to a fact that says otherwise, DT_FACTS = the chat has been read for facts.
 */
return static function (PDO $pdo): void {
    if (!Database::columnExists('base_mem_claims', 'HASH')) {
        $pdo->exec("ALTER TABLE base_mem_claims
            ADD COLUMN SOURCE VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER STATUS,
            ADD COLUMN HASH CHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER SOURCE,
            ADD COLUMN CONFLICT_ID INT UNSIGNED NOT NULL DEFAULT 0 AFTER SUPERSEDED_BY,
            ADD KEY idx_mem_claims_hash (OWNER_USER_ID, HASH)");
    }
    if (!Database::columnExists('base_mem_chats', 'DT_FACTS')) {
        $pdo->exec('ALTER TABLE base_mem_chats ADD COLUMN DT_FACTS INT UNSIGNED NOT NULL DEFAULT 0');
    }
};
