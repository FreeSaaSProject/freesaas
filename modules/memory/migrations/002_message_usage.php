<?php
declare(strict_types=1);

/** USAGE_JSON: time and tokens an answer took, shown under it. */
return static function (PDO $pdo): void {
    $st = $pdo->query("SHOW COLUMNS FROM base_mem_messages LIKE 'USAGE_JSON'");
    if ($st && $st->fetch(PDO::FETCH_ASSOC)) {
        return;
    }
    $pdo->exec("ALTER TABLE base_mem_messages ADD COLUMN USAGE_JSON VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '' AFTER MODEL");
};
