<?php
declare(strict_types=1);

final class SocialPublisherRegistry
{
    /** @var array<string,SocialPublisher> */
    private static array $drivers = [];

    public static function register(SocialPublisher $publisher): void
    {
        self::$drivers[$publisher->driverId()] = $publisher;
    }

    public static function get(string $driverId): ?SocialPublisher
    {
        return self::$drivers[$driverId] ?? null;
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_keys(self::$drivers);
    }
}
