<?php
declare(strict_types=1);

/** Thin facade over ImportIdMapRepository (SOURCE=ident). */
final class IdentIdMapRepository
{
    public static function tableReady(): bool
    {
        self::boot();
        return class_exists('ImportIdMapRepository', false) && ImportIdMapRepository::tableReady();
    }

    public static function findLocalId(string $entity, string $extId): ?int
    {
        if (!self::tableReady() || $entity === '' || $extId === '') {
            return null;
        }
        return ImportIdMapRepository::findLocalId(IdentConfig::SOURCE, IdentConfig::tenant(), $entity, $extId);
    }

    public static function findExtId(string $entity, int $localId): ?string
    {
        if (!self::tableReady() || $entity === '' || $localId < 1) {
            return null;
        }
        return ImportIdMapRepository::findExtId(IdentConfig::SOURCE, IdentConfig::tenant(), $entity, $localId);
    }

    public static function upsert(string $entity, string $extId, int $localId): void
    {
        if (!self::tableReady() || $entity === '' || $extId === '' || $localId < 1) {
            return;
        }
        ImportIdMapRepository::upsert(IdentConfig::SOURCE, IdentConfig::tenant(), $entity, $extId, $localId);
    }

    /** @return array<string,int> */
    public static function countsByEntity(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return ImportIdMapRepository::countsByEntity(IdentConfig::SOURCE, IdentConfig::tenant());
    }

    private static function boot(): void
    {
        $path = base_path('modules/import/lib/ImportIdMapRepository.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
}
