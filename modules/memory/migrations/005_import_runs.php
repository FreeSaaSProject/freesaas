<?php
declare(strict_types=1);

/** An import keeps its uploaded file, the overview and the place where it stopped. */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_mem_imports') && !Database::columnExists('base_mem_imports', 'STATE_JSON')) {
        $pdo->exec("ALTER TABLE base_mem_imports
            ADD COLUMN FILE_PATH VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER FILE_NAME,
            ADD COLUMN FILE_SIZE BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER FILE_PATH,
            ADD COLUMN STATE_JSON MEDIUMTEXT NULL AFTER STATS_JSON");
    }
};
