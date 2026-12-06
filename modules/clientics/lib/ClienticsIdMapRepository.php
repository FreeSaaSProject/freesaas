<?php
declare(strict_types=1);

/** Thin facade over ImportIdMapRepository (SOURCE=clientics). */
final class ClienticsIdMapRepository
{
    private const SOURCE = 'clientics';

    public static function tableReady(): bool
    {
        self::boot();
        return class_exists('ImportIdMapRepository', false) && ImportIdMapRepository::tableReady();
    }

    public static function findLocalId(string $accountId, string $entity, string $extId): ?int
    {
        if (!self::tableReady() || $accountId === '' || $entity === '' || $extId === '') {
            return null;
        }
        return ImportIdMapRepository::findLocalId(self::SOURCE, $accountId, $entity, $extId);
    }

    public static function findExtId(string $accountId, string $entity, int $localId): ?string
    {
        if (!self::tableReady() || $accountId === '' || $entity === '' || $localId < 1) {
            return null;
        }
        return ImportIdMapRepository::findExtId(self::SOURCE, $accountId, $entity, $localId);
    }

    public static function upsert(string $accountId, string $entity, string $extId, int $localId): void
    {
        if (!self::tableReady() || $accountId === '' || $entity === '' || $extId === '' || $localId < 1) {
            return;
        }
        ImportIdMapRepository::upsert(self::SOURCE, $accountId, $entity, $extId, $localId);
    }

    /** @return array<string,int> entity => count */
    public static function countsByEntity(string $accountId = ''): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return ImportIdMapRepository::countsByEntity(self::SOURCE, $accountId);
    }

    private static function boot(): void
    {
        $path = base_path('modules/import/lib/ImportIdMapRepository.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
}
