<?php
declare(strict_types=1);

final class SocialAssetStore
{
    private const ALLOWED = [
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
        'application/octet-stream' => 'bin',
    ];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_assets')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, TITLE AS title, STORAGE_PATH AS storage_path, MIME AS mime, BYTES AS bytes,
                    DURATION_SEC AS duration_sec, POSTER_MEDIA_ID AS poster_media_id, META_JSON AS meta_json,
                    DT_CREATE AS dt_create
             FROM base_social_assets WHERE ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ? self::normalize($row) : null;
    }

    /** @return list<array<string,mixed>> */
    public static function listAll(int $limit = 100): array
    {
        if (!Database::tableExists('base_social_assets')) {
            return [];
        }
        $limit = max(1, min(500, $limit));
        $st = Database::pdo()->query(
            'SELECT ID AS id, TITLE AS title, STORAGE_PATH AS storage_path, MIME AS mime, BYTES AS bytes,
                    DURATION_SEC AS duration_sec, POSTER_MEDIA_ID AS poster_media_id, META_JSON AS meta_json,
                    DT_CREATE AS dt_create
             FROM base_social_assets ORDER BY ID DESC LIMIT ' . $limit
        );
        $out = [];
        while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
            $out[] = self::normalize($row);
        }

        return $out;
    }

    /**
     * @param array{name?:string,tmp_name?:string,error?:int,size?:int,type?:string} $file
     * @return array<string,mixed>
     */
    public static function upload(array $file, string $title = ''): array
    {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(t('social.err.upload_failed', ['code' => (string)$err]));
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new InvalidArgumentException(t('social.err.upload_failed', ['code' => 'tmp']));
        }
        $orig = (string)($file['name'] ?? 'video.mp4');
        $mime = (string)($file['type'] ?? 'application/octet-stream');
        $ext = self::extFor($mime, $orig);
        $root = SocialConfig::storageRoot();
        if (!is_dir($root) && !mkdir($root, 0755, true) && !is_dir($root)) {
            throw new RuntimeException('Cannot create storage root');
        }
        $rel = date('Y/m') . '/' . bin2hex(random_bytes(8)) . '.' . $ext;
        $absDir = $root . '/' . dirname($rel);
        if (!is_dir($absDir) && !mkdir($absDir, 0755, true) && !is_dir($absDir)) {
            throw new RuntimeException('Cannot create asset dir');
        }
        $abs = $root . '/' . $rel;
        if (!move_uploaded_file($tmp, $abs)) {
            throw new RuntimeException('move_uploaded_file failed');
        }
        $bytes = (int)filesize($abs);
        Database::pdo()->prepare(
            'INSERT INTO base_social_assets (TITLE, STORAGE_PATH, MIME, BYTES, DURATION_SEC, POSTER_MEDIA_ID, META_JSON, DT_CREATE)
             VALUES (?,?,?,?,0,0,NULL,?)'
        )->execute([
            substr($title !== '' ? $title : $orig, 0, 255),
            $rel,
            substr($mime, 0, 128),
            $bytes,
            time(),
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        SocialJournal::log('asset.upload', 'asset', $id, ['bytes' => $bytes, 'mime' => $mime]);
        $row = self::find($id);
        if ($row === null) {
            throw new RuntimeException('asset missing after insert');
        }

        return $row;
    }

    public static function absolutePath(string $storagePath): string
    {
        $storagePath = ltrim(str_replace('\\', '/', $storagePath), '/');

        return SocialConfig::storageRoot() . '/' . $storagePath;
    }

    public static function streamUrl(int $id): string
    {
        return '/social/assets/' . $id . '/file';
    }

    public static function publicUrl(int $id): string
    {
        $base = SocialConfig::publicBaseUrl();
        $path = self::streamUrl($id);
        if ($base === '') {
            return $path;
        }

        return $base . $path;
    }

    public static function delete(int $id): void
    {
        $row = self::find($id);
        if ($row === null) {
            return;
        }
        $abs = self::absolutePath((string)$row['storage_path']);
        if (is_file($abs)) {
            @unlink($abs);
        }
        Database::pdo()->prepare('DELETE FROM base_social_post_media WHERE ASSET_ID = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM base_social_assets WHERE ID = ?')->execute([$id]);
        SocialJournal::log('asset.delete', 'asset', $id, []);
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['bytes'] = (int)$row['bytes'];
        $row['duration_sec'] = (int)$row['duration_sec'];
        $row['poster_media_id'] = (int)$row['poster_media_id'];
        $row['dt_create'] = (int)$row['dt_create'];
        $meta = [];
        if (!empty($row['meta_json'])) {
            $decoded = json_decode((string)$row['meta_json'], true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }
        $row['meta'] = $meta;
        unset($row['meta_json']);
        $row['file_url'] = self::streamUrl($row['id']);

        return $row;
    }

    private static function extFor(string $mime, string $filename): string
    {
        $mime = strtolower(trim($mime));
        if (isset(self::ALLOWED[$mime]) && self::ALLOWED[$mime] !== 'bin') {
            return self::ALLOWED[$mime];
        }
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (in_array($ext, ['mp4', 'webm', 'mov'], true)) {
            return $ext;
        }

        return 'mp4';
    }
}
