<?php
declare(strict_types=1);

/** Thin facade over ImportIdMapRepository (SOURCE=amocrm). */
final class AmocrmIdMapRepository
{
    private const SOURCE = 'amocrm';

    public static function tableReady(): bool
    {
        self::boot();
        return class_exists('ImportIdMapRepository', false) && ImportIdMapRepository::tableReady();
    }

    public static function findLocalId(string $account, string $entity, string $extId): ?int
    {
        if (!self::tableReady() || $account === '' || $entity === '' || $extId === '') {
            return null;
        }
        return ImportIdMapRepository::findLocalId(self::SOURCE, $account, $entity, $extId);
    }

    public static function findExtId(string $account, string $entity, int $localId): ?string
    {
        if (!self::tableReady() || $localId < 1) {
            return null;
        }
        return ImportIdMapRepository::findExtId(self::SOURCE, $account, $entity, $localId);
    }

    public static function upsert(string $account, string $entity, string $extId, int $localId): void
    {
        if (!self::tableReady() || $localId < 1) {
            return;
        }
        ImportIdMapRepository::upsert(self::SOURCE, $account, $entity, $extId, $localId);
    }

    /** @return array<string,int> */
    public static function countsByEntity(string $account = ''): array
    {
        if (!self::tableReady()) {
            return [];
        }
        return ImportIdMapRepository::countsByEntity(self::SOURCE, $account);
    }

    private static function boot(): void
    {
        $path = base_path('modules/import/lib/ImportIdMapRepository.php');
        if (is_file($path)) {
            require_once $path;
        }
    }
}
