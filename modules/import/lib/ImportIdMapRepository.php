<?php
declare(strict_types=1);

/** Canonical external↔local id map for all bridges + POS/tabular (RM-12/21). */
final class ImportIdMapRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_import_id_map');
    }

    public static function findLocalId(string $source, string $tenant, string $entity, string $extId): ?int
    {
        if (!self::tableReady() || $source === '' || $entity === '' || $extId === '') {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT LOCAL_ID FROM base_import_id_map
             WHERE SOURCE = ? AND TENANT = ? AND ENTITY = ? AND EXT_ID = ? LIMIT 1'
        );
        $st->execute([$source, $tenant, $entity, $extId]);
        $v = $st->fetchColumn();
        return $v !== false ? (int)$v : null;
    }

    public static function findExtId(string $source, string $tenant, string $entity, int $localId): ?string
    {
        if (!self::tableReady() || $source === '' || $entity === '' || $localId < 1) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT EXT_ID FROM base_import_id_map
             WHERE SOURCE = ? AND TENANT = ? AND ENTITY = ? AND LOCAL_ID = ? LIMIT 1'
        );
        $st->execute([$source, $tenant, $entity, $localId]);
        $v = $st->fetchColumn();
        return $v !== false ? (string)$v : null;
    }

    /**
     * @param bool $pseudo row was created in the `pseudonymized` data mode (PSEUDO=1): ImportPseudoExit purges these
     */
    public static function upsert(string $source, string $tenant, string $entity, string $extId, int $localId, bool $pseudo = false): void
    {
        if (!self::tableReady() || $source === '' || $entity === '' || $extId === '' || $localId < 1) {
            return;
        }
        if (Database::columnExists('base_import_id_map', 'PSEUDO')) {
            Database::pdo()->prepare(
                'INSERT INTO base_import_id_map (SOURCE, TENANT, ENTITY, EXT_ID, LOCAL_ID, UPDATED_AT, PSEUDO)
                 VALUES (?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE LOCAL_ID = VALUES(LOCAL_ID), UPDATED_AT = VALUES(UPDATED_AT), PSEUDO = VALUES(PSEUDO)'
            )->execute([$source, $tenant, $entity, $extId, $localId, time(), $pseudo ? 1 : 0]);
            return;
        }
        Database::pdo()->prepare(
            'INSERT INTO base_import_id_map (SOURCE, TENANT, ENTITY, EXT_ID, LOCAL_ID, UPDATED_AT)
             VALUES (?,?,?,?,?,?)
             ON DUPLICATE KEY UPDATE LOCAL_ID = VALUES(LOCAL_ID), UPDATED_AT = VALUES(UPDATED_AT)'
        )->execute([$source, $tenant, $entity, $extId, $localId, time()]);
    }

    /** @return array<string,int> */
    public static function countsByEntity(string $source, string $tenant = ''): array
    {
        if (!self::tableReady() || $source === '') {
            return [];
        }
        if ($tenant !== '') {
            $st = Database::pdo()->prepare(
                'SELECT ENTITY, COUNT(*) AS c FROM base_import_id_map
                 WHERE SOURCE = ? AND TENANT = ? GROUP BY ENTITY'
            );
            $st->execute([$source, $tenant]);
        } else {
            $st = Database::pdo()->prepare(
                'SELECT ENTITY, COUNT(*) AS c FROM base_import_id_map WHERE SOURCE = ? GROUP BY ENTITY'
            );
            $st->execute([$source]);
        }
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(string)$row['ENTITY']] = (int)$row['c'];
        }
        return $out;
    }

    public static function deleteByLocal(string $source, string $tenant, string $entity, int $localId): void
    {
        if (!self::tableReady() || $localId < 1) {
            return;
        }
        Database::pdo()->prepare(
            'DELETE FROM base_import_id_map WHERE SOURCE = ? AND TENANT = ? AND ENTITY = ? AND LOCAL_ID = ?'
        )->execute([$source, $tenant, $entity, $localId]);
    }
}
