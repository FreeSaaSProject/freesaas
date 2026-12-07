<?php
declare(strict_types=1);

/**
 * Classify backup failure messages (capacity vs transient) for pause / cooldown.
 */
final class BackupErrors
{
    public const CAPACITY_LOCAL = 'disk_local';
    public const CAPACITY_REMOTE = 'disk_remote';

    /**
     * @return ?string self::CAPACITY_LOCAL|self::CAPACITY_REMOTE|null
     */
    public static function capacityKind(string $msg): ?string
    {
        $m = strtolower(trim($msg));
        if ($m === '') {
            return null;
        }
        if (
            strpos($m, 'disk full') !== false
            || strpos($m, 'no space left') !== false
            || strpos($m, 'enospc') !== false
            || strpos($m, 'disk_space') !== false
            || preg_match('/\bdisk[_\s-]?space\b/', $m)
            || strpos($m, 'write error (disk full') !== false
            || preg_match('/\b\d+\s*mi?b\b.*\bfree\b/', $m)
            || preg_match('/\bfree\b.*\b\d+\s*mi?b\b/', $m)
            || strpos($m, 'var/backups') !== false && (strpos($m, 'free') !== false || strpos($m, 'свобод') !== false)
            || (strpos($m, 'свобод') !== false && (strpos($m, 'мест') !== false || strpos($m, 'миб') !== false))
            || (strpos($m, '可用空间') !== false || strpos($m, '空间不足') !== false)
        ) {
            return self::CAPACITY_LOCAL;
        }
        // FTP / remote quota style failures
        if (
            preg_match('/\b(552|553)\b/', $m)
            || strpos($m, 'quota') !== false
            || strpos($m, 'disk quota') !== false
            || strpos($m, 'insufficient storage') !== false
            || strpos($m, 'storage full') !== false
            || strpos($m, 'no space on') !== false
            || strpos($m, 'out of space') !== false
        ) {
            return self::CAPACITY_REMOTE;
        }
        return null;
    }

    public static function isCapacityFailure(string $msg): bool
    {
        return self::capacityKind($msg) !== null;
    }
}
