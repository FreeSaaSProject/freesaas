<?php
declare(strict_types=1);

/** Thin facade over ImportIdMapRepository (SOURCE=yclients). */
final class YclientsIdMapRepository
{
    private const SOURCE = 'yclients';

    public static function tableReady(): bool
    {
        self::boot();
        return class_exists('ImportIdMapRepository', false) && ImportIdMapRepository::tableReady();
    }

    public static function findLocalId(int $companyId, string $entity, string $extId): ?int
    {
        if (!self::tableReady() || $companyId < 1 || $entity === '' || $extId === '') {
            return null;
        }
        return ImportIdMapRepository::findLocalId(self::SOURCE, (string)$companyId, $entity, $extId);
    }

    public static function upsert(int $companyId, string $entity, string $extId, int $localId): void
    {
        if (!self::tableReady() || $companyId < 1 || $entity === '' || $extId === '' || $localId < 1) {
            return;
        }
        ImportIdMapRepository::upsert(self::SOURCE, (string)$companyId, $entity, $extId, $localId);
    }

    /** @return array<string,int> entity => count */
    public static function countsByEntity(int $companyId = 0): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return ImportIdMapRepository::countsByEntity(
            self::SOURCE,
            $companyId > 0 ? (string)$companyId : ''
        );
    }

    private static function boot(): void
    {
        $path = base_path('modules/import/lib/ImportIdMapRepository.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
}
