<?php
declare(strict_types=1);

/** Suppress outbox echo while applying inbound Medesk writes. */
final class MedeskSyncContext
{
    private static string $origin = '';

    public static function begin(string $origin = 'medesk'): void
    {
        self::$origin = trim($origin) !== '' ? trim($origin) : 'medesk';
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
