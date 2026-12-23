<?php
declare(strict_types=1);

/**
 * Facts about database-hub operations, and the list of journal tables a restore must not overwrite.
 *
 * The platform only announces facts through `security.event` (no-op when the security module is off).
 * Journal tables are declared by their owners in module.json → data.journal.
 */
final class DbJournal
{
    /** @var list<string>|null */
    private static $tables = null;

    /**
     * Announce one fact. Never throws: journaling must not break the operation.
     *
     * @param array<string,mixed> $data
     */
    public static function note(string $type, string $severity, array $data = []): void
    {
        try {
            EventBus::emit('security.event', [
                'type' => $type,
                'severity' => $severity,
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            // ignore
        }
    }

    /** Short non-reversible handle of a secret (never the secret itself). */
    public static function fingerprint(string $secret): string
    {
        $secret = trim($secret);
        if ($secret === '') {
            return '';
        }

        return substr(hash('sha256', 'db-journal|' . $secret), 0, 12);
    }

    /**
     * Tables declared as journals in any module.json on disk (enabled or not).
     *
     * @return list<string>
     */
    public static function declaredTables(): array
    {
        if (self::$tables !== null) {
            return self::$tables;
        }
        $out = [];
        if (class_exists('ModuleManager', false)) {
            foreach (ModuleManager::all() as $meta) {
                $list = $meta['data']['journal'] ?? null;
                if (!is_array($list)) {
                    continue;
                }
                foreach ($list as $table) {
                    $table = (string)$table;
                    if (preg_match('/^base_[a-z0-9_]+$/i', $table) === 1) {
                        $out[$table] = true;
                    }
                }
            }
        }
        self::$tables = array_keys($out);
        sort(self::$tables);

        return self::$tables;
    }

    public static function isJournalTable(string $table): bool
    {
        return in_array($table, self::declaredTables(), true);
    }

    /**
     * Journal tables that already hold rows: a restore keeps them and skips the dump's copy.
     * A missing or empty table is not listed, so a move onto a fresh instance can import history.
     *
     * @return list<string>
     */
    public static function tablesToPreserve(): array
    {
        $out = [];
        foreach (self::declaredTables() as $table) {
            try {
                if (!Database::tableExists($table)) {
                    continue;
                }
                $n = (int)Database::pdo()->query(
                    'SELECT COUNT(*) FROM `' . str_replace('`', '``', $table) . '`'
                )->fetchColumn();
                if ($n > 0) {
                    $out[] = $table;
                }
            } catch (Throwable $e) {
                // A table we cannot read is left to the restore.
            }
        }

        return $out;
    }

    /** Test seam. */
    public static function reset(): void
    {
        self::$tables = null;
    }
}
