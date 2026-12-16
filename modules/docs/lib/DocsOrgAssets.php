<?php
declare(strict_types=1);

/**
 * Organization stamp / signature PNG uploads for docs settings.
 * Files under assets/uploads/docs/ (web-served); URLs stored in docs.org.
 */
final class DocsOrgAssets
{
    public const KIND_SIGNATURE = 'signature';
    public const KIND_STAMP = 'stamp';

    private const MAX_BYTES = 2097152; // 2 MiB

    public static function dir(): string
    {
        return base_path('assets/uploads/docs');
    }

    public static function path(string $kind): string
    {
        $kind = self::normalizeKind($kind);
        return self::dir() . '/' . $kind . '.png';
    }

    /** Public URL with cache-buster, or null if missing. */
    public static function url(string $kind): ?string
    {
        $file = self::path($kind);
        if (!is_file($file)) {
            return null;
        }
        $v = (int)@filemtime($file);
        return '/assets/uploads/docs/' . self::normalizeKind($kind) . '.png?v=' . $v;
    }

    /**
     * @param array{name?:string,type?:string,tmp_name?:string,error?:int,size?:int} $file $_FILES item
     * @return string public URL stored into org.{kind}
     */
    public static function saveFromUpload(string $kind, array $file): string
    {
        $kind = self::normalizeKind($kind);
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            return '';
        }
        if ($err !== UPLOAD_ERR_OK) {
            throw new RuntimeException(t('docs.settings.asset.err_upload'));
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        $size = (int)($file['size'] ?? 0);
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new RuntimeException(t('docs.settings.asset.err_upload'));
        }
        if ($size <= 0 || $size > self::MAX_BYTES) {
            throw new RuntimeException(t('docs.settings.asset.err_size'));
        }
        $info = @getimagesize($tmp);
        if ($info === false || (int)($info[2] ?? 0) !== IMAGETYPE_PNG) {
            throw new RuntimeException(t('docs.settings.asset.err_png'));
        }
        self::ensureDir();
        $dest = self::path($kind);
        if (!@move_uploaded_file($tmp, $dest) && !@copy($tmp, $dest)) {
            throw new RuntimeException(t('docs.settings.asset.err_upload'));
        }
        @chmod($dest, 0644);
        $url = self::url($kind);
        return $url !== null ? $url : '/assets/uploads/docs/' . $kind . '.png';
    }

    public static function remove(string $kind): void
    {
        $path = self::path($kind);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private static function normalizeKind(string $kind): string
    {
        return $kind === self::KIND_STAMP ? self::KIND_STAMP : self::KIND_SIGNATURE;
    }

    private static function ensureDir(): void
    {
        $dir = self::dir();
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException(t('docs.settings.asset.err_dir'));
        }
        if (!is_writable($dir)) {
            throw new RuntimeException(t('docs.settings.asset.err_dir'));
        }
    }
}
