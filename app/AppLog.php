<?php
declare(strict_types=1);

/**
 * Structured application log: one JSON object per line in log/app.log.
 * Secrets in context keys are redacted. warn/error also go to PHP error_log.
 */
final class AppLog
{
    /** @var string|null Override path (tests). */
    private static $path = null;

    public static function setPath(?string $path): void
    {
        self::$path = $path;
    }

    public static function path(): string
    {
        if (self::$path !== null && self::$path !== '') {
            return self::$path;
        }
        return base_path('log/app.log');
    }

    /** @param array<string, mixed> $context */
    public static function debug(string $channel, string $message, array $context = []): void
    {
        self::write('debug', $channel, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function info(string $channel, string $message, array $context = []): void
    {
        self::write('info', $channel, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function warn(string $channel, string $message, array $context = []): void
    {
        self::write('warn', $channel, $message, $context);
    }

    /** @param array<string, mixed> $context */
    public static function error(string $channel, string $message, array $context = []): void
    {
        self::write('error', $channel, $message, $context);
    }

    /** @param array<string, mixed> $context */
    private static function write(string $level, string $channel, string $message, array $context): void
    {
        $row = [
            'ts' => gmdate('c'),
            'level' => $level,
            'channel' => $channel,
            'message' => $message,
            'context' => self::redact($context),
        ];
        $line = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($line)) {
            $line = '{"level":"error","channel":"applog","message":"encode failed"}';
        }
        $file = self::path();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
        if ($level === 'warn' || $level === 'error') {
            error_log('[' . $channel . '] ' . $message);
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function redact(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            $name = strtolower((string)$key);
            if (preg_match('/pass|token|secret|authorization|cookie|api[_-]?key/', $name) === 1) {
                $out[(string)$key] = '[redacted]';
                continue;
            }
            if (is_array($value)) {
                $out[(string)$key] = self::redact($value);
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $out[(string)$key] = $value;
                continue;
            }
            $out[(string)$key] = gettype($value);
        }
        return $out;
    }
}
