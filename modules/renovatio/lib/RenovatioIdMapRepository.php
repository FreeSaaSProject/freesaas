<?php
declare(strict_types=1);

/** Thin facade over ImportIdMapRepository (SOURCE=renovatio). */
final class RenovatioIdMapRepository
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
        return ImportIdMapRepository::findLocalId(RenovatioConfig::SOURCE, RenovatioConfig::tenant(), $entity, $extId);
    }

    public static function findExtId(string $entity, int $localId): ?string
    {
        if (!self::tableReady() || $entity === '' || $localId < 1) {
            return null;
        }
        return ImportIdMapRepository::findExtId(RenovatioConfig::SOURCE, RenovatioConfig::tenant(), $entity, $localId);
    }

    public static function upsert(string $entity, string $extId, int $localId): void
    {
        if (!self::tableReady() || $entity === '' || $extId === '' || $localId < 1) {
            return;
        }
        ImportIdMapRepository::upsert(RenovatioConfig::SOURCE, RenovatioConfig::tenant(), $entity, $extId, $localId);
    }

    /** @return array<string,int> */
    public static function countsByEntity(): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return ImportIdMapRepository::countsByEntity(RenovatioConfig::SOURCE, RenovatioConfig::tenant());
    }

    private static function boot(): void
    {
        $path = base_path('modules/import/lib/ImportIdMapRepository.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
}
