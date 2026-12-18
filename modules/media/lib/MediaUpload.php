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
