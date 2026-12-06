<?php
declare(strict_types=1);

final class ImportMappingCacheRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_import_mapping_cache');
    }

    public static function headersHash(array $headers): string
    {
        $norm = [];
        foreach ($headers as $h) {
            $norm[] = mb_strtolower(trim((string)$h));
        }
        sort($norm);
        return hash('sha256', implode("\n", $norm));
    }

    /** @return array<string,string>|null field => column header */
    public static function find(string $schemaKey, array $headers): ?array
    {
        if (!self::tableReady() || $schemaKey === '') {
            return null;
        }
        $hash = self::headersHash($headers);
        $st = Database::pdo()->prepare(
            'SELECT MAPPING_JSON FROM base_import_mapping_cache WHERE SCHEMA_KEY = ? AND HEADERS_HASH = ? LIMIT 1'
        );
        $st->execute([$schemaKey, $hash]);
        $raw = $st->fetchColumn();
        if ($raw === false || $raw === null || $raw === '') {
            return null;
        }
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string,string> $mapping */
    public static function save(string $schemaKey, array $headers, array $mapping): void
    {
        if (!self::tableReady() || $schemaKey === '') {
            return;
        }
        $hash = self::headersHash($headers);
        Database::pdo()->prepare(
            'INSERT INTO base_import_mapping_cache (SCHEMA_KEY, HEADERS_HASH, MAPPING_JSON, DT_UPDATE)
             VALUES (?,?,?,?)
             ON DUPLICATE KEY UPDATE MAPPING_JSON = VALUES(MAPPING_JSON), DT_UPDATE = VALUES(DT_UPDATE)'
        )->execute([$schemaKey, $hash, json_encode($mapping, JSON_UNESCAPED_UNICODE) ?: '{}', time()]);
    }
}
