<?php
declare(strict_types=1);

/** PINNED: the chat stays above the others in its project or in the common list. */
return static function (PDO $pdo): void {
    $st = $pdo->query("SHOW COLUMNS FROM base_mem_chats LIKE 'PINNED'");
    if ($st && $st->fetch(PDO::FETCH_ASSOC)) {
        return;
    }
    $pdo->exec('ALTER TABLE base_mem_chats ADD COLUMN PINNED TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER ARCHIVED');
};
