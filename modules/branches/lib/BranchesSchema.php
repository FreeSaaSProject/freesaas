<?php
declare(strict_types=1);

/**
 * Idempotent additive schema helpers for foreign tables scoped by ID_BRANCH.
 * Safe when sibling modules are enabled before or after `branches`.
 */
final class BranchesSchema
{
    /** @var list<string> */
    public const SCOPED_TABLES = [
        'base_workweeks',
        'base_events',
        'base_orders',
        'base_procedures',
        'base_tables',
        'base_resources',
        'base_cabinets',
        'base_stocks',
        'base_accounts',
        'base_site_hosts',
        'base_calls',
        // CRM: companies and deals are owned by a branch (0 = shared / network-wide).
        'base_crm_companies',
        'base_crm_deals',
    ];

    /** @var array<string,bool> */
    private static $checked = [];

    public static function ensureAll(?PDO $pdo = null): void
    {
        $pdo = $pdo ?? Database::pdo();

        if (self::tableExists($pdo, 'base_admin_statuses') && !self::colExists($pdo, 'base_admin_statuses', 'BRANCHES_ALL')) {
            $pdo->exec('ALTER TABLE `base_admin_statuses` ADD COLUMN `BRANCHES_ALL` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0');
        }

        foreach (self::SCOPED_TABLES as $table) {
            self::ensureTableBranchColumn($pdo, $table);
        }
    }

    public static function hasBranchColumn(string $table): bool
    {
        if (isset(self::$checked[$table])) {
            return self::$checked[$table];
        }
        if (!Database::tableExists($table)) {
            return self::$checked[$table] = false;
        }
        if (Database::columnExists($table, 'ID_BRANCH')) {
            return self::$checked[$table] = true;
        }
        // If branches is enabled and sibling module was enabled later, add column lazily once.
        if (class_exists('ModuleManager', false) && ModuleManager::isEnabled('branches')) {
            try {
                self::ensureTableBranchColumn(Database::pdo(), $table);
                Database::clearSchemaCache();
                return self::$checked[$table] = Database::columnExists($table, 'ID_BRANCH');
            } catch (Throwable $e) {
                return self::$checked[$table] = false;
            }
        }
        return self::$checked[$table] = false;
    }

    private static function ensureTableBranchColumn(PDO $pdo, string $table): void
    {
        if (!self::tableExists($pdo, $table)) {
            return;
        }
        if (!self::colExists($pdo, $table, 'ID_BRANCH')) {
            $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `ID_BRANCH` INT UNSIGNED NOT NULL DEFAULT 0');
        }
        $idx = 'idx_' . preg_replace('/[^a-z0-9_]/i', '', $table) . '_branch';
        if (!self::indexExists($pdo, $table, $idx)) {
            $pdo->exec('ALTER TABLE `' . $table . '` ADD INDEX `' . $idx . '` (`ID_BRANCH`)');
        }
    }

    private static function tableExists(PDO $pdo, string $table): bool
    {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
        );
        $st->execute([$table]);
        return (int)$st->fetchColumn() > 0;
    }

    private static function colExists(PDO $pdo, string $table, string $col): bool
    {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
        );
        $st->execute([$table, $col]);
        return (int)$st->fetchColumn() > 0;
    }

    private static function indexExists(PDO $pdo, string $table, string $idx): bool
    {
        $st = $pdo->prepare(
            'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?'
        );
        $st->execute([$table, $idx]);
        return (int)$st->fetchColumn() > 0;
    }
}
