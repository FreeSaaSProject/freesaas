<?php
declare(strict_types=1);

/**
 * PSEUDO flag: rows created while the instance runs in `pseudonymized` data mode.
 * The flag is what lets the instance come back to `identified` mode (ImportPseudoExit) without touching
 * anything else: the id map says exactly which local rows are analytics-only garbage.
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    foreach (['base_import_id_map', 'base_import_batches'] as $table) {
        if (!Database::tableExists($table) || Database::columnExists($table, 'PSEUDO')) {
            continue;
        }
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `PSEUDO` TINYINT UNSIGNED NOT NULL DEFAULT 0");
    }
    if (Database::tableExists('base_import_id_map')) {
        $has = $pdo->query(
            "SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'base_import_id_map' AND INDEX_NAME = 'idx_import_pseudo' LIMIT 1"
        )->fetchColumn();
        if (!$has) {
            $pdo->exec('ALTER TABLE `base_import_id_map` ADD KEY `idx_import_pseudo` (`PSEUDO`, `ENTITY`, `LOCAL_ID`)');
        }
    }
};
