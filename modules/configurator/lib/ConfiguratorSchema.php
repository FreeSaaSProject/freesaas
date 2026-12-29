<?php
declare(strict_types=1);

/**
 * The module owns no tables: it adds one column to the deal and one to the site host.
 * Both tables belong to other modules that may be installed later than this one, so the
 * migration and the first write share this idempotent step.
 */
final class ConfiguratorSchema
{
    public const DEAL_TABLE = 'base_crm_deals';
    public const DEAL_COLUMN = 'configurator_json';
    public const HOST_TABLE = 'base_site_hosts';
    public const HOST_COLUMN = 'configurator';

    public static function ensure(PDO $pdo): void
    {
        self::addColumn($pdo, self::DEAL_TABLE, self::DEAL_COLUMN, 'MEDIUMTEXT NULL');
        self::addColumn($pdo, self::HOST_TABLE, self::HOST_COLUMN, 'TINYINT(1) UNSIGNED NOT NULL DEFAULT 0');
    }

    public static function dealReady(): bool
    {
        return self::ready(self::DEAL_TABLE, self::DEAL_COLUMN);
    }

    public static function hostReady(): bool
    {
        return self::ready(self::HOST_TABLE, self::HOST_COLUMN);
    }

    private static function ready(string $table, string $column): bool
    {
        if (!Database::tableExists($table)) {
            return false;
        }
        if (Database::columnExists($table, $column)) {
            return true;
        }
        try {
            self::ensure(Database::pdo());
            Database::clearSchemaCache();
        } catch (Throwable $e) {
            return false;
        }

        return Database::columnExists($table, $column);
    }

    private static function addColumn(PDO $pdo, string $table, string $column, string $ddl): void
    {
        $st = $pdo->prepare(
            'SELECT
                (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?) AS t,
                (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?) AS c'
        );
        $st->execute([$table, $table, $column]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        if ((int)($row['t'] ?? 0) < 1 || (int)($row['c'] ?? 0) > 0) {
            return;
        }
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$ddl}");
    }
}
