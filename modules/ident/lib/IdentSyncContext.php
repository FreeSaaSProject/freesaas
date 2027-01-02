<?php
declare(strict_types=1);

/** Suppress outbox echo while applying inbound Ident writes. */
final class IdentSyncContext
{
    private static string $origin = '';

    public static function begin(string $origin = 'ident'): void
    {
        self::$origin = trim($origin) !== '' ? trim($origin) : 'ident';
    }

    public static function end(): void
    {
        self::$origin = '';
    }

    public static function isExternal(): bool
    {
        return self::$origin !== '';
    }

    /** @param array<string,mixed> $payload */
    public static function withOrigin(array $payload): array
    {
        if (self::$origin !== '') {
            $payload['sync_origin'] = self::$origin;
        }
        return $payload;
    }
}
