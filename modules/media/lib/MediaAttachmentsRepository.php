<?php
declare(strict_types=1);

final class MediaAttachmentsRepository
{
    /** VISIBILITY of a row no list shows: 0 = private, 1 = public, 2 = owner only. */
    public const OWNER_ONLY = 2;

    public const OWNER_PROCEDURES = 'base_procedures';

    private static function selectColumns(): string
    {
        $cols = 'a.ID AS id, a.DT_CREATE AS dt_create, a.ID_AUTHOR AS id_author,
                    a.OWNER_TABLE AS owner_table, a.OWNER_ID AS owner_id, a.KIND AS kind,
                    a.STORAGE_PATH AS storage_path, a.THUMB_PATH AS thumb_path,
                    a.MIME AS mime, a.BYTES AS bytes, a.WIDTH AS width, a.HEIGHT AS height,
                    a.ORIGINAL_NAME AS original_name, a.META_JSON AS meta_json';
        if (Database::columnExists('base_media_attachments', 'VISIBILITY')) {
            $cols .= ', a.VISIBILITY AS visibility';
        }
        if (Database::columnExists('base_media_attachments', 'PUBLIC_TOKEN')) {
            $cols .= ', a.PUBLIC_TOKEN AS public_token';
        }
        return $cols;
    }

    /**
     * @param array{
     *   owner_table?:string,
     *   owner_id?:int|null,
     *   kind?:string,
     *   id_user?:int|null,
     *   q?:string,
     *   visibility?:int|null,
     *   limit?:int,
     *   offset?:int,
     *   owner_only?:bool
     * } $opts owner_only: include private rows, the caller has checked MediaAcl for this owner
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_media_attachments')) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        if (empty($opts['owner_only']) && Database::columnExists('base_media_attachments', 'VISIBILITY')) {
            $where[] = 'a.VISIBILITY < ' . self::OWNER_ONLY;
        }
        $ownerTable = trim((string)($opts['owner_table'] ?? ''));
        if ($ownerTable !== '') {
            $where[] = 'a.OWNER_TABLE = ?';
            $params[] = $ownerTable;
        }
        if (array_key_exists('owner_id', $opts) && $opts['owner_id'] !== null) {
            $where[] = 'a.OWNER_ID = ?';
            $params[] = max(0, (int)$opts['owner_id']);
        }
        $kind = trim((string)($opts['kind'] ?? ''));
        if ($kind !== '') {
            $where[] = 'a.KIND = ?';
            $params[] = $kind;
        }
        if (array_key_exists('visibility', $opts) && $opts['visibility'] !== null
            && Database::columnExists('base_media_attachments', 'VISIBILITY')
        ) {
            $where[] = 'a.VISIBILITY = ?';
            $params[] = (int)$opts['visibility'] === 1 ? 1 : 0;
        }
        $idUser = (int)($opts['id_user'] ?? 0);
        $join = '';
        if ($idUser > 0) {
            $join = ' INNER JOIN base_procedures p ON a.OWNER_TABLE = \'base_procedures\' AND a.OWNER_ID = p.ID ';
            $where[] = 'p.ID_USER = ?';
            $params[] = $idUser;
        }
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(a.ORIGINAL_NAME LIKE ? OR CAST(a.ID AS CHAR) = ? OR CAST(a.OWNER_ID AS CHAR) = ?)';
            $like = '%' . $q . '%';
            $params[] = $like;
            $params[] = $q;
            $params[] = $q;
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_media_attachments a' . $join . ' WHERE ' . $sqlWhere
        );
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();
        $limit = max(1, min(200, (int)($opts['limit'] ?? 50)));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectColumns() . '
             FROM base_media_attachments a' . $join . '
             WHERE ' . $sqlWhere . '
             ORDER BY a.ID DESC
             LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute($params);
        $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return ['items' => $items, 'total' => $total];
    }

    /** @return list<array<string,mixed>> */
    public static function listForOwner(string $ownerTable, int $ownerId): array
    {
        $r = self::list([
            'owner_table' => $ownerTable,
            'owner_id' => $ownerId,
            'limit' => 200,
            'offset' => 0,
        ]);
        return $r['items'];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_media_attachments')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectColumns() . '
             FROM base_media_attachments a WHERE a.ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function findPublic(int $id, string $token): ?array
    {
        $token = strtolower(trim($token));
        if ($id < 1 || !preg_match('/^[a-f0-9]{32}$/', $token)
            || !Database::tableExists('base_media_attachments')
            || !Database::columnExists('base_media_attachments', 'PUBLIC_TOKEN')
        ) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectColumns() . '
             FROM base_media_attachments a
             WHERE a.ID = ? AND a.VISIBILITY = 1 AND a.PUBLIC_TOKEN = ?
             LIMIT 1'
        );
        $st->execute([$id, $token]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Stored original with this content of the same author. @return array<string,mixed>|null */
    public static function findOriginal(int $authorId, string $sha256): ?array
    {
        $st = Database::pdo()->prepare(
            "SELECT STORAGE_PATH storage_path, THUMB_PATH thumb_path, MIME mime, BYTES bytes, WIDTH width, HEIGHT height, SHA256 sha256
             FROM base_media_attachments WHERE ID_AUTHOR = ? AND SHA256 = ? AND STORAGE_PATH <> '' LIMIT 1"
        );
        $st->execute([$authorId, $sha256]);

        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function create(array $data): int
    {
        $hasVis = Database::columnExists('base_media_attachments', 'VISIBILITY');
        $hasTok = Database::columnExists('base_media_attachments', 'PUBLIC_TOKEN');
        if ($hasVis && $hasTok) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_media_attachments
                 (DT_CREATE, ID_AUTHOR, OWNER_TABLE, OWNER_ID, KIND, VISIBILITY, PUBLIC_TOKEN,
                  STORAGE_PATH, THUMB_PATH, MIME, BYTES, WIDTH, HEIGHT, ORIGINAL_NAME, META_JSON)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                time(),
                max(0, (int)($data['id_author'] ?? 0)),
                (string)$data['owner_table'],
                max(0, (int)$data['owner_id']),
                (string)$data['kind'],
                max(0, min(self::OWNER_ONLY, (int)($data['visibility'] ?? 0))),
                $data['public_token'] !== null && $data['public_token'] !== ''
                    ? (string)$data['public_token']
                    : null,
                (string)$data['storage_path'],
                (string)($data['thumb_path'] ?? ''),
                (string)($data['mime'] ?? ''),
                max(0, (int)($data['bytes'] ?? 0)),
                max(0, (int)($data['width'] ?? 0)),
                max(0, (int)($data['height'] ?? 0)),
                mb_substr((string)($data['original_name'] ?? ''), 0, 255),
                isset($data['meta_json']) ? (string)$data['meta_json'] : null,
            ]);
        } else {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_media_attachments
                 (DT_CREATE, ID_AUTHOR, OWNER_TABLE, OWNER_ID, KIND, STORAGE_PATH, THUMB_PATH,
                  MIME, BYTES, WIDTH, HEIGHT, ORIGINAL_NAME, META_JSON)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                time(),
                max(0, (int)($data['id_author'] ?? 0)),
                (string)$data['owner_table'],
                max(0, (int)$data['owner_id']),
                (string)$data['kind'],
                (string)$data['storage_path'],
                (string)($data['thumb_path'] ?? ''),
                (string)($data['mime'] ?? ''),
                max(0, (int)($data['bytes'] ?? 0)),
                max(0, (int)($data['width'] ?? 0)),
                max(0, (int)($data['height'] ?? 0)),
                mb_substr((string)($data['original_name'] ?? ''), 0, 255),
                isset($data['meta_json']) ? (string)$data['meta_json'] : null,
            ]);
        }
        $id = (int)Database::pdo()->lastInsertId();
        if (($data['sha256'] ?? '') !== '') {
            Database::pdo()->prepare('UPDATE base_media_attachments SET SHA256 = ? WHERE ID = ?')->execute([(string)$data['sha256'], $id]);
        }

        return $id;
    }

    /**
     * Patch META_JSON (merge alt/caption maps). Returns enriched row or null.
     *
     * @param array<string,mixed> $patch
     * @return array<string,mixed>|null
     */
    public static function updateMeta(int $id, array $patch): ?array
    {
        $row = self::find($id);
        if ($row === null) {
            return null;
        }
        $meta = MediaPublic::mergeMeta(MediaPublic::decodeMeta((string)($row['meta_json'] ?? '')), $patch);
        $json = $meta === [] ? null : (string)json_encode($meta, JSON_UNESCAPED_UNICODE);
        Database::pdo()->prepare('UPDATE base_media_attachments SET META_JSON = ? WHERE ID = ?')->execute([$json, $id]);
        $fresh = self::find($id);

        return $fresh !== null ? MediaPublic::enrich($fresh) : null;
    }

    public static function deleteForOwnerKind(string $ownerTable, int $ownerId, string $kind): int
    {
        if (!Database::tableExists('base_media_attachments')) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_media_attachments
             WHERE OWNER_TABLE = ? AND OWNER_ID = ? AND KIND = ?'
        );
        $st->execute([$ownerTable, max(0, $ownerId), $kind]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        return self::deleteByIds($ids);
    }

    /** @param bool $ownerOnly also rows closed to administrators, for the module that owns them */
    public static function deleteByIds(array $ids, bool $ownerOnly = false): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_media_attachments')) {
            return 0;
        }
        $store = MediaStore::make();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $guard = $ownerOnly || !Database::columnExists('base_media_attachments', 'VISIBILITY') ? '' : ' AND VISIBILITY < ' . self::OWNER_ONLY;
        $st = Database::pdo()->prepare("SELECT * FROM base_media_attachments WHERE ID IN ($placeholders)" . $guard);
        $st->execute($ids);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        $del = Database::pdo()->prepare("DELETE FROM base_media_attachments WHERE ID IN ($placeholders)" . $guard);
        $del->execute($ids);
        // One stored original may serve several rows.
        foreach ($rows as $row) {
            if (($row['SHA256'] ?? '') === '' || self::findOriginal((int)$row['ID_AUTHOR'], (string)$row['SHA256']) === null) {
                $store->deletePaths((string)$row['STORAGE_PATH'], (string)$row['THUMB_PATH']);
            }
        }
        return $del->rowCount();
    }

    /** @return array<string,int> kind => count */
    public static function countsByKind(string $ownerTable, int $ownerId): array
    {
        if (!Database::tableExists('base_media_attachments')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT KIND AS kind, COUNT(*) AS c FROM base_media_attachments
             WHERE OWNER_TABLE = ? AND OWNER_ID = ? GROUP BY KIND'
        );
        $st->execute([$ownerTable, max(0, $ownerId)]);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $out[(string)$row['kind']] = (int)$row['c'];
        }
        return $out;
    }
}
