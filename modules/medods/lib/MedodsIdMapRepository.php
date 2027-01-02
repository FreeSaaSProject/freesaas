<?php
declare(strict_types=1);

/** Thin facade over ImportIdMapRepository (SOURCE=medods). */
final class MedodsIdMapRepository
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
        return ImportIdMapRepository::findLocalId(MedodsConfig::SOURCE, MedodsConfig::tenant(), $entity, $extId);
    }

    public static function findExtId(string $entity, int $localId): ?string
    {
        if (!self::tableReady() || $entity === '' || $localId < 1) {
            return null;
        }
        return ImportIdMapRepository::findExtId(MedodsConfig::SOURCE, MedodsConfig::tenant(), $entity, $localId);
    }

    public static function upsert(string $entity, string $extId, int $localId): void
    {
        if (!self::tableReady() || $entity === '' || $extId === '' || $localId < 1) {
            return;
        }
        ImportIdMapRepository::upsert(MedodsConfig::SOURCE, MedodsConfig::tenant(), $entity, $extId, $localId);
    }

    /** @return array<string,int> */
    public static function countsByEntity(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return ImportIdMapRepository::countsByEntity(MedodsConfig::SOURCE, MedodsConfig::tenant());
    }

    private static function boot(): void
    {
        $path = base_path('modules/import/lib/ImportIdMapRepository.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
}
