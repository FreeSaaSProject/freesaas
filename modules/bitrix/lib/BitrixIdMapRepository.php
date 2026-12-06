<?php
declare(strict_types=1);

/** Thin facade over ImportIdMapRepository (SOURCE=bitrix). */
final class BitrixIdMapRepository
{
    private const SOURCE = 'bitrix';

    public static function tableReady(): bool
    {
        self::boot();
        return class_exists('ImportIdMapRepository', false) && ImportIdMapRepository::tableReady();
    }

    public static function findLocalId(string $portal, string $entity, string $extId): ?int
    {
        if (!self::tableReady() || $portal === '' || $entity === '' || $extId === '') {
            return null;
        }
        return ImportIdMapRepository::findLocalId(self::SOURCE, $portal, $entity, $extId);
    }

    public static function findExtId(string $portal, string $entity, int $localId): ?string
    {
        if (!self::tableReady() || $portal === '' || $entity === '' || $localId < 1) {
            return null;
        }
        return ImportIdMapRepository::findExtId(self::SOURCE, $portal, $entity, $localId);
    }

    public static function upsert(string $portal, string $entity, string $extId, int $localId): void
    {
        if (!self::tableReady() || $portal === '' || $entity === '' || $extId === '' || $localId < 1) {
            return;
        }
        ImportIdMapRepository::upsert(self::SOURCE, $portal, $entity, $extId, $localId);
    }

    /** @return array<string,int> */
    public static function countsByEntity(string $portal = ''): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return ImportIdMapRepository::countsByEntity(self::SOURCE, $portal);
    }

    private static function boot(): void
    {
        $path = base_path('modules/import/lib/ImportIdMapRepository.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
}
