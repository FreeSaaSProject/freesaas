<?php
declare(strict_types=1);

/** Suppress outbox echo while applying inbound Infodent writes. */
final class InfodentSyncContext
{
    private static string $origin = '';

    public static function begin(string $origin = 'infodent'): void
    {
        self::$origin = trim($origin) !== '' ? trim($origin) : 'infodent';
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
