<?php
declare(strict_types=1);

/** Boot import hub classes when the module is on disk. */
final class DentistPlusImportHub
{
    public static function boot(): bool
    {
        if (!Config::moduleEnabled('import')) {
            return false;
        }
        foreach ([
            'ImportIdMapRepository.php',
            'ImportBatchesRepository.php',
            'ImportPhone.php',
            'ImportApply.php',
            'ImportDataMode.php',
        ] as $file) {
            $path = base_path('modules/import/lib/' . $file);
            if (!is_file($path)) {
                return false;
            }
            require_once $path;
        }
        return class_exists('ImportApply', false) && DentistPlusIdMapRepository::tableReady();
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public static function apply(array $payload): array
    {
        if (!self::boot()) {
            return ['ok' => false, 'error' => 'import module / id map required', 'created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 1];
        }
        $payload['schema_version'] = $payload['schema_version'] ?? '1';
        $payload['source'] = DentistPlusConfig::SOURCE;
        $payload['tenant'] = DentistPlusConfig::tenant();
        return ImportApply::apply($payload);
    }
}
