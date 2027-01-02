<?php
declare(strict_types=1);

/**
 * Load backups libraries without enabling the module.
 * Restore from a pack is a platform operation; the folder must still be on disk.
 */
final class BackupLibs
{
    public static function boot(): void
    {
        $dir = __DIR__;
        foreach ([
            'BackupConfig.php',
            'BackupErrors.php',
            'BackupRepository.php',
            'BackupTarget.php',
            'BackupFtpTarget.php',
            'BackupTarWriter.php',
            'BackupCrypto.php',
            'BackupSources.php',
            'BackupNotify.php',
            'BackupRunner.php',
            'BackupRestore.php',
            'BackupDoctor.php',
            'BackupCdc.php',
            'BackupStandby.php',
            'BackupReplica.php',
        ] as $file) {
            $path = $dir . '/' . $file;
            if (is_file($path)) {
                require_once $path;
            }
        }
        if (!class_exists('BackupRestore', false)) {
            throw new RuntimeException('backups module libraries missing on disk');
        }
    }
}
