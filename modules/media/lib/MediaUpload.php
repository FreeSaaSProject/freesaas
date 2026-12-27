<?php
declare(strict_types=1);

final class MediaUpload
{
    /**
     * @param array<string,mixed> $file $_FILES element
     * @param array{visibility?:string,skip_acl?:bool,id_author?:int,meta?:array<string,mixed>,alt?:mixed,caption?:mixed} $opts
     * @return array<string,mixed> created attachment row (enriched)
     */
    public static function fromUpload(string $ownerTable, int $ownerId, string $kind, array $file, array $opts = []): array
    {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err !== UPLOAD_ERR_OK) {
            throw new InvalidArgumentException(t('media.err.upload_failed', ['code' => (string)$err]));
        }
        $tmp = (string)($file['tmp_name'] ?? '');
        $name = (string)($file['name'] ?? 'upload.jpg');
        $processed = MediaImage::processUpload($tmp, $name);
        try {
            return self::ingest($ownerTable, $ownerId, $kind, $processed, $opts);
        } finally {
            MediaImage::cleanupTemp($processed);
        }
    }

    /**
     * @param array{visibility?:string,skip_acl?:bool,id_author?:int,meta?:array<string,mixed>,alt?:mixed,caption?:mixed} $opts
     * @return array<string,mixed>
     */
    public static function fromBase64(
        string $ownerTable,
        int $ownerId,
        string $kind,
        string $contentBase64,
        string $filename = '',
        array $opts = []
    ): array {
        $processed = MediaImage::processBase64($contentBase64, $filename !== '' ? $filename : 'upload.jpg');
        try {
            return self::ingest($ownerTable, $ownerId, $kind, $processed, $opts);
        } finally {
            MediaImage::cleanupTemp($processed);
        }
    }

    /**
     * @param array{path:string,thumb:string,mime:string,bytes:int,width:int,height:int,original_name?:string,work_dir?:string} $processed
     * @param array{visibility?:string,skip_acl?:bool,id_author?:int,meta?:array<string,mixed>,alt?:mixed,caption?:mixed} $opts
     * @return array<string,mixed>
     */
    public static function ingest(
        string $ownerTable,
        int $ownerId,
        string $kind,
        array $processed,
        array $opts = []
    ): array {
        $ownerTable = MediaOwners::normalizeTable($ownerTable);
        $kind = MediaOwners::normalizeKind($kind);
        if (!MediaOwners::isRegistered($ownerTable)) {
            throw new InvalidArgumentException(t('media.err.bad_owner'));
        }
        if (!MediaOwners::isValidKind($ownerTable, $kind)) {
            throw new InvalidArgumentException(t('media.err.bad_kind'));
        }
        if (MediaOwners::isOwnerOnly($ownerTable)) {
            throw new RuntimeException(t('media.err.forbidden')); // see original()
        }
        if (MediaOwners::isLibrary($ownerTable)) {
            $ownerId = 0;
        } elseif ($ownerId < 1) {
            throw new InvalidArgumentException(t('media.err.bad_owner'));
        }
        $skipAcl = !empty($opts['skip_acl']);
        if (!$skipAcl && !MediaAcl::canUploadOwner($ownerTable, $ownerId)) {
            throw new RuntimeException(t('media.err.forbidden'));
        }

        $visibility = self::resolveVisibility($ownerTable, (string)($opts['visibility'] ?? ''));
        $publicToken = $visibility === 'public' ? MediaPublic::newToken() : null;

        if (in_array($kind, MediaOwners::replaceKinds($ownerTable), true)) {
            MediaAttachmentsRepository::deleteForOwnerKind($ownerTable, $ownerId, $kind);
        }

        $store = MediaStore::make();
        $paths = $store->putProcessed($ownerTable, $ownerId, $processed);
        $idAuthor = array_key_exists('id_author', $opts)
            ? max(0, (int)$opts['id_author'])
            : max(0, Auth::userId());
        $metaPatch = [];
        if (isset($opts['meta']) && is_array($opts['meta'])) {
            $metaPatch = $opts['meta'];
        }
        if (array_key_exists('alt', $opts)) {
            $metaPatch['alt'] = $opts['alt'];
        }
        if (array_key_exists('caption', $opts)) {
            $metaPatch['caption'] = $opts['caption'];
        }
        $meta = $metaPatch !== [] ? MediaPublic::mergeMeta([], $metaPatch) : [];
        $id = MediaAttachmentsRepository::create([
            'id_author' => $idAuthor,
            'owner_table' => $ownerTable,
            'owner_id' => $ownerId,
            'kind' => $kind,
            'visibility' => $visibility === 'public' ? 1 : 0,
            'public_token' => $publicToken,
            'storage_path' => $paths['storage_path'],
            'thumb_path' => $paths['thumb_path'],
            'mime' => $processed['mime'],
            'bytes' => $processed['bytes'],
            'width' => $processed['width'],
            'height' => $processed['height'],
            'original_name' => $processed['original_name'] ?? '',
            'meta_json' => $meta !== [] ? (string)json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
        ]);
        $row = MediaAttachmentsRepository::find($id);
        if ($row === null) {
            throw new RuntimeException(t('media.err.create_failed'));
        }
        $row = MediaPublic::enrich($row);
        EventBus::emit('media.attachment.created', [
            'item' => $row,
            'owner_table' => $ownerTable,
            'owner_id' => $ownerId,
            'kind' => $kind,
        ]);
        return $row;
    }

    /** Extensions of stored originals; anything else is kept as .bin and only ever downloaded. */
    private const ORIGINAL_EXT = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif', 'application/pdf' => 'pdf',
        'text/plain' => 'txt', 'audio/mpeg' => 'mp3', 'audio/x-wav' => 'wav', 'audio/wav' => 'wav', 'audio/ogg' => 'ogg',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'application/zip' => 'zip',
    ];

    /**
     * Attaches any file unchanged to an `owner_only` owner, images get a thumbnail. The same content of the same
     * author is stored once. $path '' = the file itself is lost, only its name is kept.
     *
     * @param array<string,mixed> $meta
     */
    public static function original(string $ownerTable, int $ownerId, string $kind, string $path, string $name, int $authorId, array $meta = []): int
    {
        if (!MediaOwners::isOwnerOnly($ownerTable) || !MediaOwners::isValidKind($ownerTable, $kind) || $ownerId < 1 || $authorId < 1) {
            throw new InvalidArgumentException(t('media.err.bad_owner'));
        }
        $row = ['storage_path' => '', 'thumb_path' => '', 'mime' => '', 'bytes' => 0, 'width' => 0, 'height' => 0, 'sha256' => ''];
        if ($path !== '') {
            $sha = (string)hash_file('sha256', $path);
            $row = MediaAttachmentsRepository::findOriginal($authorId, $sha);
            if ($row === null) {
                $mime = substr(strtolower((string)((new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream')), 0, 127);
                $size = strpos($mime, 'image/') === 0 ? @getimagesize($path) : false;
                $thumb = is_array($size) ? MediaImage::thumbnail($path, $mime) : '';
                try {
                    $row = MediaStore::make()->putOriginal($ownerTable, $path, self::ORIGINAL_EXT[$mime] ?? 'bin', $thumb)
                        + ['mime' => $mime, 'bytes' => (int)filesize($path), 'width' => (int)($size[0] ?? 0), 'height' => (int)($size[1] ?? 0), 'sha256' => $sha];
                } finally {
                    if ($thumb !== '') {
                        @unlink($thumb);
                    }
                }
            }
        }

        return MediaAttachmentsRepository::create([
            'id_author' => $authorId,
            'owner_table' => MediaOwners::normalizeTable($ownerTable),
            'owner_id' => $ownerId,
            'kind' => $kind,
            'visibility' => MediaAttachmentsRepository::OWNER_ONLY,
            'public_token' => null,
            'original_name' => $name,
            'meta_json' => $meta !== [] ? (string)json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) : null,
        ] + $row);
    }

    private static function resolveVisibility(string $ownerTable, string $requested): string
    {
        $requested = strtolower(trim($requested));
        $default = MediaOwners::defaultVisibility($ownerTable);
        if ($requested === '') {
            return $default;
        }
        if ($requested === 'public') {
            if (!MediaOwners::allowPublic($ownerTable)) {
                throw new InvalidArgumentException(t('media.err.public_forbidden'));
            }
            return 'public';
        }
        if ($requested === 'private') {
            return 'private';
        }
        throw new InvalidArgumentException(t('media.err.bad_visibility'));
    }
}
