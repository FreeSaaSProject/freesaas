<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/BranchesSchema.php';

/**
 * Additive ID_BRANCH columns on operational tables + BRANCHES_ALL flag on base_admin_statuses.
 * Foreign tables are NOT listed in modules/branches/module.json -> tables[].
 */
return static function (PDO $pdo): void {
    BranchesSchema::ensureAll($pdo);
};
