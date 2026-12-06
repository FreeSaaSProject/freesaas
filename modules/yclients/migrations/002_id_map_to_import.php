<?php
declare(strict_types=1);

/**
 * Move YClients id map into canonical base_import_id_map, then drop legacy table.
 *
 * @return callable(PDO):void
 */
return static function (PDO $pdo): void {
    $hasImport = (bool)$pdo->query(
        "SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'base_import_id_map' LIMIT 1"
    )->fetchColumn();
    $hasOld = (bool)$pdo->query(
        "SELECT 1 FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'base_yclients_id_map' LIMIT 1"
    )->fetchColumn();

    if ($hasImport && $hasOld) {
        $pdo->exec(
            "INSERT INTO base_import_id_map (SOURCE, TENANT, ENTITY, EXT_ID, LOCAL_ID, UPDATED_AT)
             SELECT 'yclients', CAST(company_id AS CHAR), entity, ext_id, local_id, updated_at
             FROM base_yclients_id_map
             ON DUPLICATE KEY UPDATE
               LOCAL_ID = VALUES(LOCAL_ID),
               UPDATED_AT = VALUES(UPDATED_AT)"
        );
    }

    if ($hasOld) {
        $pdo->exec('DROP TABLE IF EXISTS base_yclients_id_map');
    }
};
