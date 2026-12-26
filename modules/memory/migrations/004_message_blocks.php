<?php
declare(strict_types=1);

/** Charts and other blocks shown with an answer. */
return static function (PDO $pdo): void {
    if (Database::tableExists('base_mem_messages') && !Database::columnExists('base_mem_messages', 'BLOCKS_JSON')) {
        $pdo->exec('ALTER TABLE base_mem_messages ADD COLUMN BLOCKS_JSON MEDIUMTEXT NULL AFTER USAGE_JSON');
    }
};
