<?php
declare(strict_types=1);

/**
 * CLI output helpers: human text or JSON (--format=json).
 * Exit codes: 0 ok, 1 fail, 2 usage.
 */
final class Cli
{
    public const EXIT_OK = 0;
    public const EXIT_FAIL = 1;
    public const EXIT_USAGE = 2;

    /** @var bool */
    private static $json = false;

    /**
     * Commands owned by platform dispatch in bin/freesaas.php.
     *
     * @var list<string>
     */
    private const PLATFORM = [
        'system', 'bootstrap', 'bootstrap-from-backup', 'setup-key', 'rescue',
        'module', 'migrate', 'db', 'locale', 'health', 'doctor', 'disk', 'i18n',
        'update', 'cron', 'user', 'package', 'secrets', 'agent', 'help',
    ];

    /**
     * @var array<string, array{module:string,help:list<string>,handler:callable}>
     */
    private static array $commands = [];

    public static function setJson(bool $json): void
    {
        self::$json = $json;
    }

    public static function isJson(): bool
    {
        return self::$json;
    }

    /**
     * @param list<string> $argv
     * @return array{0: list<string>, 1: array<string, string|bool>}
     */
    public static function parseArgv(array $argv): array
    {
        $args = [];
        $opts = [];
        array_shift($argv); // script
        foreach ($argv as $raw) {
            if ($raw === '--') {
                continue;
            }
            if (strpos($raw, '--') === 0) {
                $body = substr($raw, 2);
                if ($body === '') {
                    continue;
                }
                if (strpos($body, '=') !== false) {
                    [$k, $v] = explode('=', $body, 2);
                    $opts[$k] = $v;
                } else {
                    $opts[$body] = true;
                }
                continue;
            }
            $args[] = $raw;
        }
        if (!empty($opts['format']) && strtolower((string)$opts['format']) === 'json') {
            self::$json = true;
        }
        if (!empty($opts['json'])) {
            self::$json = true;
        }
        return [$args, $opts];
    }

    /**
     * @param mixed $data
     */
    public static function emit($data, int $exitCode = self::EXIT_OK): void
    {
        if (self::$json) {
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n";
        } elseif (is_string($data)) {
            echo $data;
            if ($data !== '' && substr($data, -1) !== "\n") {
                echo "\n";
            }
        } elseif (is_array($data)) {
            self::emitTextTree($data);
        } else {
            echo (string)$data . "\n";
        }
        exit($exitCode);
    }

    public static function fail(string $message, int $exitCode = self::EXIT_FAIL): void
    {
        if (self::$json) {
            echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            fwrite(STDERR, $message . "\n");
        }
        exit($exitCode);
    }

    public static function usage(string $text): void
    {
        self::fail($text, self::EXIT_USAGE);
    }

    /**
     * Register a module-owned CLI command. Call from the module bootstrap.
     *
     * @param array{module?:string,help?:list<string>|string,handler?:callable} $def
     */
    public static function register(string $name, array $def): void
    {
        $name = strtolower(trim($name));
        if ($name === '' || !preg_match('/^[a-z][a-z0-9-]*$/', $name)) {
            throw new RuntimeException('CLI command name must be a lowercase id');
        }
        if (in_array($name, self::PLATFORM, true)) {
            throw new RuntimeException('CLI command reserved by platform: ' . $name);
        }
        $module = trim((string)($def['module'] ?? ''));
        if ($module === '') {
            throw new RuntimeException('CLI command ' . $name . ' needs module');
        }
        if (!isset($def['handler']) || !is_callable($def['handler'])) {
            throw new RuntimeException('CLI command ' . $name . ' needs handler');
        }
        if (isset(self::$commands[$name])) {
            throw new RuntimeException('CLI command already registered: ' . $name);
        }
        $help = [];
        if (isset($def['help']) && is_string($def['help']) && $def['help'] !== '') {
            $help[] = $def['help'];
        } elseif (isset($def['help']) && is_array($def['help'])) {
            foreach ($def['help'] as $line) {
                $line = trim((string)$line);
                if ($line !== '') {
                    $help[] = $line;
                }
            }
        }
        self::$commands[$name] = [
            'module' => $module,
            'help' => $help,
            'handler' => $def['handler'],
        ];
    }

    public static function has(string $name): bool
    {
        return isset(self::$commands[strtolower(trim($name))]);
    }

    /**
     * @param list<string> $args
     * @param array<string, string|bool> $opts
     */
    public static function dispatch(string $name, array $args, array $opts): bool
    {
        $name = strtolower(trim($name));
        if (!isset(self::$commands[$name])) {
            return false;
        }
        $sub = (string)($args[1] ?? '');
        (self::$commands[$name]['handler'])($sub, $args, $opts);

        return true;
    }

    /** Help lines of commands registered by enabled modules in this process. */
    public static function helpText(): string
    {
        if (self::$commands === []) {
            return '';
        }
        $lines = [];
        foreach (self::$commands as $row) {
            foreach ($row['help'] as $line) {
                $lines[] = '  ' . $line;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Emit an AgentOps-style result and exit.
     *
     * @param array<string,mixed> $r
     */
    public static function emitOps(array $r): void
    {
        $ok = !empty($r['ok']);
        if (isset($r['status']) && !isset($r['ok'])) {
            $ok = ($r['status'] !== 'fail');
        }
        unset($r['http']);
        self::emit($r, $ok ? self::EXIT_OK : self::EXIT_FAIL);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function emitTextTree(array $data, int $indent = 0): void
    {
        $pad = str_repeat('  ', $indent);
        foreach ($data as $k => $v) {
            if (is_int($k)) {
                if (is_array($v)) {
                    self::emitTextTree($v, $indent);
                } else {
                    echo $pad . '- ' . self::scalar($v) . "\n";
                }
                continue;
            }
            if (is_array($v)) {
                $isList = $v === [] || array_keys($v) === range(0, count($v) - 1);
                if ($isList && $v !== [] && !is_array(reset($v))) {
                    echo $pad . $k . ': ' . implode(', ', array_map([self::class, 'scalar'], $v)) . "\n";
                } elseif ($isList) {
                    echo $pad . $k . ":\n";
                    foreach ($v as $row) {
                        if (is_array($row)) {
                            echo $pad . "  -\n";
                            self::emitTextTree($row, $indent + 2);
                        } else {
                            echo $pad . '  - ' . self::scalar($row) . "\n";
                        }
                    }
                } else {
                    echo $pad . $k . ":\n";
                    self::emitTextTree($v, $indent + 1);
                }
            } else {
                echo $pad . $k . ': ' . self::scalar($v) . "\n";
            }
        }
    }

    /** @param mixed $v */
    private static function scalar($v): string
    {
        if ($v === null) {
            return 'null';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        return (string)$v;
    }
}
