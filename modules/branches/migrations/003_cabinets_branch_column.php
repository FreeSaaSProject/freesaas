<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/BranchesSchema.php';

/**
 * Additive ID_BRANCH on base_cabinets (rooms belong to a physical branch).
 * Foreign table: not listed in modules/branches/module.json -> tables[].
 */
return static function (PDO $pdo): void {
    BranchesSchema::ensureAll($pdo);
};
