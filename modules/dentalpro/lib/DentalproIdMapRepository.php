<?php
declare(strict_types=1);

/** Thin facade over ImportIdMapRepository (SOURCE=dentalpro). */
final class DentalproIdMapRepository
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
        return ImportIdMapRepository::findLocalId(DentalproConfig::SOURCE, DentalproConfig::tenant(), $entity, $extId);
    }

    public static function findExtId(string $entity, int $localId): ?string
    {
        if (!self::tableReady() || $entity === '' || $localId < 1) {
            return null;
        }
        return ImportIdMapRepository::findExtId(DentalproConfig::SOURCE, DentalproConfig::tenant(), $entity, $localId);
    }

    public static function upsert(string $entity, string $extId, int $localId): void
    {
        if (!self::tableReady() || $entity === '' || $extId === '' || $localId < 1) {
            return;
        }
        ImportIdMapRepository::upsert(DentalproConfig::SOURCE, DentalproConfig::tenant(), $entity, $extId, $localId);
    }

    /** @return array<string,int> */
    public static function countsByEntity(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return ImportIdMapRepository::countsByEntity(DentalproConfig::SOURCE, DentalproConfig::tenant());
    }

    private static function boot(): void
    {
        $path = base_path('modules/import/lib/ImportIdMapRepository.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
}
