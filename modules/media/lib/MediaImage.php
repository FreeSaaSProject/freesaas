<?php
declare(strict_types=1);

/**
 * GD resize / thumb / EXIF strip for media uploads.
 */
final class MediaImage
{
    /** JPEG thumbnail of an image that is stored as is; '' when it cannot be decoded. The caller removes the file. */
    public static function thumbnail(string $path, string $mime): string
    {
        return self::reduced($path, $mime, MediaConfig::thumbEdgePx(), 80);
    }

    /** JPEG copy no longer than $edge on a side, upright, on white, without metadata; '' when it cannot be decoded. The caller removes the file. */
    public static function reduced(string $path, string $mime, int $edge, int $quality): string
    {
        $info = @getimagesize($path);
        if (!is_array($info) || !function_exists('imagecreatefromjpeg')) {
            return '';
        }
        // About 5 bytes per pixel in GD: a huge picture stays without a thumbnail instead of exhausting memory.
        $limit = trim((string)ini_get('memory_limit'));
        $bytes = (int)$limit * (['k' => 1024, 'm' => 1048576, 'g' => 1073741824][strtolower(substr($limit, -1))] ?? 1);
        $free = $bytes > 0 ? $bytes - memory_get_usage(true) - 16777216 : 536870912;
        if ($info[0] * $info[1] * 5 > min($free, 536870912)) {
            return '';
        }
        $src = @self::load($path, $mime);
        $out = $src !== null ? tempnam(sys_get_temp_dir(), 'fsmt') : false;
        if ($src === null || $out === false) {
            return '';
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $k = min(1, $edge / max($w, $h));
        $dst = imagecreatetruecolor(max(1, (int)round($w * $k)), max(1, (int)round($h * $k)));
        imagefilledrectangle($dst, 0, 0, imagesx($dst), imagesy($dst), 0xFFFFFF);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
        // Phones store the picture as the sensor saw it and only note how to turn it.
        $turn = [3 => 180, 6 => -90, 8 => 90][$mime === 'image/jpeg' && function_exists('exif_read_data') ? (int)(@exif_read_data($path)['Orientation'] ?? 0) : 0] ?? 0;
        $ok = imagejpeg($turn !== 0 ? (imagerotate($dst, $turn, 0xFFFFFF) ?: $dst) : $dst, $out, $quality);
        if (!$ok) {
            @unlink($out);
        }

        return $ok ? $out : '';
    }

    /**
     * @return array{path:string,thumb:string,mime:string,bytes:int,width:int,height:int,work_dir:string,original_name:string}
     */
    public static function processBase64(string $contentBase64, string $originalName = 'upload.jpg'): array
    {
        $raw = trim($contentBase64);
        if (str_starts_with($raw, 'data:') && str_contains($raw, 'base64,')) {
            $raw = substr($raw, (int)strpos($raw, 'base64,') + 7);
        }
        $bin = base64_decode($raw, true);
        if ($bin === false || $bin === '') {
            throw new InvalidArgumentException(t('media.err.bad_base64'));
        }
        if (strlen($bin) > MediaConfig::maxUploadBytes()) {
            throw new InvalidArgumentException(t('media.err.upload_too_large'));
        }
        $workDir = rtrim(sys_get_temp_dir(), '/') . '/freesaas_media_b64_' . bin2hex(random_bytes(4));
        if (!@mkdir($workDir, 0700, true) && !is_dir($workDir)) {
            throw new RuntimeException(t('media.err.temp_dir'));
        }
        $tmpPath = $workDir . '/src.bin';
        if (@file_put_contents($tmpPath, $bin) === false) {
            @rmdir($workDir);
            throw new RuntimeException(t('media.err.storage_write'));
        }
        try {
            $processed = self::processUpload($tmpPath, $originalName);
            // Merge work dirs so cleanupTemp removes the base64 staging dir too.
            $processed['work_dir_b64'] = $workDir;
            return $processed;
        } catch (Throwable $e) {
            @unlink($tmpPath);
            @rmdir($workDir);
            throw $e;
        } finally {
            if (is_file($tmpPath)) {
                @unlink($tmpPath);
            }
        }
    }

    /**
     * @return array{path:string,thumb:string,mime:string,bytes:int,width:int,height:int,work_dir:string,original_name:string}
     */
    public static function processUpload(string $tmpPath, string $originalName): array
    {
        if (!is_file($tmpPath) || !is_readable($tmpPath)) {
            throw new InvalidArgumentException(t('media.err.upload_unreadable'));
        }
        $size = (int)filesize($tmpPath);
        if ($size < 1) {
            throw new InvalidArgumentException(t('media.err.upload_empty'));
        }
        if ($size > MediaConfig::maxUploadBytes()) {
            throw new InvalidArgumentException(t('media.err.upload_too_large'));
        }
        $info = @getimagesize($tmpPath);
        if (!is_array($info) || empty($info[0]) || empty($info[1])) {
            throw new InvalidArgumentException(t('media.err.not_image'));
        }
        $mime = strtolower((string)($info['mime'] ?? ''));
        if (!in_array($mime, MediaConfig::allowedMimes(), true)) {
            throw new InvalidArgumentException(t('media.err.mime_forbidden', ['mime' => $mime]));
        }
        $src = self::load($tmpPath, $mime);
        if ($src === null) {
            throw new InvalidArgumentException(t('media.err.decode_failed'));
        }
        if (MediaConfig::stripExif() && function_exists('exif_read_data') && ($mime === 'image/jpeg' || $mime === 'image/jpg')) {
            // Re-encoding without EXIF is enough; no extra step.
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $maxEdge = MediaConfig::maxEdgePx();
        $master = self::scaleToEdge($src, $w, $h, $maxEdge);
        if ($master !== $src) {
            $src = null; // GD handle is freed by refcount
        }
        $mw = imagesx($master);
        $mh = imagesy($master);
        $thumbEdge = MediaConfig::thumbEdgePx();
        $thumb = self::scaleToEdge($master, $mw, $mh, $thumbEdge);

        $workDir = rtrim(sys_get_temp_dir(), '/') . '/freesaas_media_' . bin2hex(random_bytes(4));
        if (!@mkdir($workDir, 0700, true) && !is_dir($workDir)) {
            $master = null;
            $thumb = null;
            throw new RuntimeException(t('media.err.temp_dir'));
        }
        $outMime = 'image/jpeg';
        $masterPath = $workDir . '/master.jpg';
        $thumbPath = $workDir . '/thumb.jpg';
        $q = MediaConfig::jpegQuality();
        if (!imagejpeg($master, $masterPath, $q)) {
            self::cleanupWork($workDir, $master, $thumb);
            throw new RuntimeException(t('media.err.encode_failed'));
        }
        if (!imagejpeg($thumb, $thumbPath, max(60, $q - 5))) {
            self::cleanupWork($workDir, $master, $thumb);
            throw new RuntimeException(t('media.err.encode_failed'));
        }
        $thumb = null;
        $master = null;

        return [
            'path' => $masterPath,
            'thumb' => $thumbPath,
            'mime' => $outMime,
            'bytes' => (int)filesize($masterPath),
            'width' => $mw,
            'height' => $mh,
            'work_dir' => $workDir,
            'original_name' => mb_substr(basename($originalName), 0, 255),
        ];
    }

    /** @param resource|\GdImage $img */
    private static function scaleToEdge($img, int $w, int $h, int $maxEdge)
    {
        $long = max($w, $h);
        if ($long <= $maxEdge || $maxEdge < 1) {
            return $img;
        }
        $scale = $maxEdge / $long;
        $nw = max(1, (int)round($w * $scale));
        $nh = max(1, (int)round($h * $scale));
        $dst = imagecreatetruecolor($nw, $nh);
        if ($dst === false) {
            return $img;
        }
        imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
        return $dst;
    }

    /** @return resource|\GdImage|null */
    private static function load(string $path, string $mime)
    {
        switch ($mime) {
            case 'image/jpeg':
            case 'image/jpg':
                return @imagecreatefromjpeg($path) ?: null;
            case 'image/png':
                return @imagecreatefrompng($path) ?: null;
            case 'image/webp':
                if (!function_exists('imagecreatefromwebp')) {
                    return null;
                }
                return @imagecreatefromwebp($path) ?: null;
            case 'image/gif':
                return @imagecreatefromgif($path) ?: null;
            default:
                return null;
        }
    }

    /** @param resource|object|null $a */
    /** @param resource|object|null $b */
    private static function cleanupWork(string $dir, $a, $b): void
    {
        // GD handles are released when the caller's references go out of scope.
        foreach ([$dir . '/master.jpg', $dir . '/thumb.jpg'] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($dir);
    }

    public static function cleanupTemp(array $processed): void
    {
        foreach (['path', 'thumb'] as $k) {
            $p = (string)($processed[$k] ?? '');
            if ($p !== '' && is_file($p)) {
                @unlink($p);
            }
        }
        foreach (['work_dir', 'work_dir_b64'] as $dk) {
            $dir = (string)($processed[$dk] ?? '');
            if ($dir !== '' && is_dir($dir)) {
                foreach (glob($dir . '/*') ?: [] as $f) {
                    if (is_file($f)) {
                        @unlink($f);
                    }
                }
                @rmdir($dir);
            }
        }
    }
}
