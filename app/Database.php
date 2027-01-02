<?php
declare(strict_types=1);

final class Database
{
    private static $pdo = null;

    /** @var array<string,bool> */
    private static $tableCache = [];

    /** @var array<string,bool> */
    private static $columnCache = [];

    /** @var array<string,list<array<string,mixed>>> */
    private static $requiredCache = [];

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }
        $host = (string)Config::get('connect', 'host', '127.0.0.1');
        $db = (string)Config::get('connect', 'dbase', 'freesaas');
        $user = (string)Config::get('connect', 'user_db', 'root');
        $pass = (string)Config::get('connect', 'pass_db', '');
        $socket = (string)Config::get('connect', 'socket', '');

        if ($socket !== '') {
            $dsn = sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $socket, $db);
        } else {
            $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $host, $db);
        }

        self::$pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        self::applySessionTimezone(self::$pdo);
        return self::$pdo;
    }

    /**
     * Align MySQL session TZ with app.timezone so FROM_UNIXTIME day keys match PHP.
     * Uses numeric offset (+04:00) — works without mysql timezone tables on shared hosting.
     */
    private static function applySessionTimezone(PDO $pdo): void
    {
        $name = (string)Config::get('app', 'timezone', 'UTC');
        if ($name === '') {
            $name = 'UTC';
        }
        try {
            $tz = new DateTimeZone($name);
        } catch (Throwable $e) {
            $tz = new DateTimeZone('UTC');
        }
        $offset = (new DateTime('now', $tz))->format('P');
        $pdo->exec('SET time_zone = ' . $pdo->quote($offset));
    }

    /** Drop cached PDO (e.g. after sleep / "No such file or directory" socket errors). */
    public static function reset(): void
    {
        self::$pdo = null;
    }

    /** Ping or reconnect. Returns fresh PDO. */
    public static function ensureConnected(): PDO
    {
        try {
            if (self::$pdo instanceof PDO) {
                self::$pdo->query('SELECT 1');
                return self::$pdo;
            }
        } catch (Throwable $e) {
            self::$pdo = null;
        }
        return self::pdo();
    }

    public static function tableExists(string $table): bool
    {
        if (array_key_exists($table, self::$tableCache)) {
            return self::$tableCache[$table];
        }
        $st = self::pdo()->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1'
        );
        $st->execute([$table]);
        return self::$tableCache[$table] = (bool)$st->fetchColumn();
    }

    public static function columnExists(string $table, string $column): bool
    {
        $key = $table . '.' . $column;
        if (array_key_exists($key, self::$columnCache)) {
            return self::$columnCache[$key];
        }
        $st = self::pdo()->prepare(
            'SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $st->execute([$table, $column]);
        return self::$columnCache[$key] = (bool)$st->fetchColumn();
    }

    /**
     * True for missing table/column SQLSTATE (42S02 / 42S22) — schema migrate needed.
     */
    public static function isMissingSchemaError(Throwable $e): bool
    {
        if ($e instanceof PDOException) {
            $state = (string)($e->errorInfo[0] ?? $e->getCode());
            if ($state === '42S02' || $state === '42S22') {
                return true;
            }
        }
        $msg = $e->getMessage();
        return stripos($msg, 'Unknown column') !== false
            || stripos($msg, "doesn't exist") !== false
            || stripos($msg, 'Base table or view not found') !== false;
    }

    /**
     * Neutral values for the columns an INSERT would leave out although the schema demands them
     * (`NOT NULL` without `DEFAULT`, not auto-increment, not generated): strict SQL mode refuses such an INSERT
     * with error 1364. Numbers get 0, dates 1970-01-01, enums their first value, text and everything else ''.
     * Lets an INSERT keep working on a table that still carries columns the code no longer knows about.
     *
     * @param list<string> $provided columns the INSERT already sets (case-insensitive)
     * @return array<string,int|string> column => value to append
     */
    public static function requiredColumnDefaults(string $table, array $provided): array
    {
        if (!isset(self::$requiredCache[$table])) {
            $st = self::pdo()->prepare(
                'SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, EXTRA FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND IS_NULLABLE = \'NO\' AND COLUMN_DEFAULT IS NULL'
            );
            $st->execute([$table]);
            self::$requiredCache[$table] = $st->fetchAll() ?: [];
        }
        $have = [];
        foreach ($provided as $c) {
            $have[strtolower($c)] = true;
        }
        $numeric = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint', 'decimal', 'numeric', 'float', 'double', 'real', 'bit', 'year'];
        $out = [];
        foreach (self::$requiredCache[$table] as $c) {
            $name = (string)$c['COLUMN_NAME'];
            $extra = strtolower((string)$c['EXTRA']);
            if (isset($have[strtolower($name)]) || str_contains($extra, 'auto_increment') || str_contains($extra, 'generated')) {
                continue;
            }
            $type = strtolower((string)$c['DATA_TYPE']);
            if (in_array($type, $numeric, true)) {
                $out[$name] = 0;
            } elseif ($type === 'date') {
                $out[$name] = '1970-01-01';
            } elseif ($type === 'datetime' || $type === 'timestamp') {
                $out[$name] = '1970-01-01 00:00:01';
            } elseif ($type === 'time') {
                $out[$name] = '00:00:00';
            } elseif ($type === 'enum' && preg_match("/^enum\\('((?:[^']|'')*)'/i", (string)$c['COLUMN_TYPE'], $m)) {
                $out[$name] = str_replace("''", "'", $m[1]);
            } elseif ($type === 'json') {
                $out[$name] = 'null';
            } else {
                $out[$name] = '';
            }
        }
        return $out;
    }

    /** Clear table/column existence caches (call after schema migrations). */
    public static function clearSchemaCache(): void
    {
        self::$tableCache = [];
        self::$columnCache = [];
        self::$requiredCache = [];
    }
}
