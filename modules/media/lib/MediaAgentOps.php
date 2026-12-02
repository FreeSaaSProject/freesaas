<?php
declare(strict_types=1);

/** Surface A (/agent/media/*) — agent_token upload + catalog. */
final class MediaAgentOps
{
    public static function register(): void
    {
        AgentOps::registerModuleOp('GET', '/agent/media/owners', 'media.agent.owners', [self::class, 'owners'], [
            'description' => 'List registered media owners / kinds / visibility defaults',
        ]);
        AgentOps::registerModuleOp('GET', '/agent/media/for-owner', 'media.agent.for_owner', [self::class, 'forOwner'], [
            'description' => 'List attachments for owner_table + owner_id. Query: owner_table, owner_id, kind?',
            'query' => ['owner_table', 'owner_id', 'kind'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/media/upload', 'media.agent.upload', [self::class, 'upload'], [
            'description' => 'Upload image. Body: owner_table (default media_library), owner_id, kind, content_base64, filename?, visibility?',
            'body' => ['owner_table', 'owner_id', 'kind', 'content_base64', 'filename', 'visibility'],
        ]);

        foreach ([
            '/agent/media/owners' => ['GET'],
            '/agent/media/for-owner' => ['GET'],
            '/agent/media/upload' => ['POST'],
        ] as $path => $methods) {
            ModuleManager::registerRoute($path, [
                'module' => 'media',
                'public' => true,
                'csrf' => false,
                'methods' => $methods,
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function owners(): array
    {
        return [
            'ok' => true,
            'owners' => MediaOwners::catalog(),
        ];
    }

    /** @return array<string,mixed> */
    public static function forOwner(): array
    {
        $ownerTable = MediaOwners::normalizeTable((string)($_GET['owner_table'] ?? ''));
        $ownerId = (int)($_GET['owner_id'] ?? 0);
        $kind = MediaOwners::normalizeKind((string)($_GET['kind'] ?? ''));
        if (!MediaOwners::isRegistered($ownerTable)) {
            return ['ok' => false, 'error' => t('media.err.bad_owner'), 'http' => 400];
        }
        if (!MediaOwners::isLibrary($ownerTable) && $ownerId < 1) {
            return ['ok' => false, 'error' => t('media.err.bad_owner'), 'http' => 400];
        }
        if (MediaOwners::isLibrary($ownerTable)) {
            $ownerId = 0;
        }
        $opts = [
            'owner_table' => $ownerTable,
            'owner_id' => $ownerId,
            'limit' => 200,
            'offset' => 0,
        ];
        if ($kind !== '') {
            $opts['kind'] = $kind;
        }
        $res = MediaAttachmentsRepository::list($opts);
        $items = [];
        foreach ($res['items'] as $row) {
            $items[] = MediaPublic::enrich($row);
        }
        return [
            'ok' => true,
            'owner_table' => $ownerTable,
            'owner_id' => $ownerId,
            'items' => $items,
            'total' => $res['total'],
        ];
    }

    /** @return array<string,mixed> */
    public static function upload(): array
    {
        if (!function_exists('imagecreatefromjpeg')) {
            return ['ok' => false, 'error' => t('media.err.gd_required'), 'http' => 500];
        }
        $in = AgentOps::requestInput();
        $ownerTable = MediaOwners::normalizeTable((string)($in['owner_table'] ?? MediaOwners::LIBRARY));
        if ($ownerTable === '') {
            $ownerTable = MediaOwners::LIBRARY;
        }
        $ownerId = (int)($in['owner_id'] ?? 0);
        $kind = MediaOwners::normalizeKind((string)($in['kind'] ?? ''));
        if ($kind === '') {
            $kinds = MediaOwners::kindsFor($ownerTable);
            $kind = $kinds[0] ?? 'image';
        }
        $b64 = (string)($in['content_base64'] ?? $in['content'] ?? '');
        $filename = trim((string)($in['filename'] ?? 'upload.jpg'));
        $visibility = trim((string)($in['visibility'] ?? ''));
        if ($b64 === '') {
            return ['ok' => false, 'error' => t('media.err.bad_base64'), 'http' => 400];
        }
        try {
            $opts = ['skip_acl' => true, 'id_author' => 0];
            if ($visibility !== '') {
                $opts['visibility'] = $visibility;
            }
            $row = MediaUpload::fromBase64($ownerTable, $ownerId, $kind, $b64, $filename, $opts);
            return [
                'ok' => true,
                'item' => $row,
                'public_url' => $row['public_url'] ?? null,
                'thumb_url' => $row['thumb_url'] ?? null,
                'message' => t('media.flash.uploaded'),
                'http' => 200,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
    }
}
