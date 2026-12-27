<?php
declare(strict_types=1);

/** Files of personal chats, kept by the optional `media` module in its owner-only mode. */
final class MemFiles
{
    public const MESSAGE = 'base_mem_messages';
    public const PROJECT = 'base_projects';
    public const IMPORT = 'base_mem_imports';

    private int $uid;

    public function __construct(MemScope $scope)
    {
        $this->uid = $scope->ownerId();
    }

    /** Owner-only originals exist since media 0.2.0. */
    private static function supported(): bool
    {
        return class_exists('MediaUpload', false) && method_exists('MediaUpload', 'original');
    }

    public static function ready(): bool
    {
        return self::supported() && MediaOwners::isOwnerOnly(self::MESSAGE) && Database::columnExists('base_media_attachments', 'SHA256');
    }

    /** `media` boots before `memory`: modules are loaded in alphabetical order. */
    public static function register(): void
    {
        if (!self::supported()) {
            return;
        }
        foreach ([self::MESSAGE, self::PROJECT, self::IMPORT] as $t) {
            MediaOwners::register($t, ['kinds' => ['image', 'file'], 'visibility' => 'private', 'allow_public' => false, 'owner_only' => true]);
        }
        EventBus::on('media.owner.acl', [self::class, 'acl']);
    }

    /** @param array<string,mixed> $p @return array<string,mixed> */
    public static function acl(array $p): array
    {
        $t = (string)($p['owner_table'] ?? '');
        $id = (int)($p['owner_id'] ?? 0);
        $uid = Auth::userId();
        if ($t === self::MESSAGE || $t === self::IMPORT) {
            $st = Database::pdo()->prepare("SELECT 1 FROM {$t} WHERE ID = ? AND OWNER_USER_ID = ?");
            $st->execute([$id, $uid]);
            $p['allowed'] = $uid > 0 && Auth::can('memory.use') && $st->fetchColumn() !== false;
        } elseif ($t === self::PROJECT) {
            $row = ProjectsRepository::find($id);
            $p['allowed'] = $row !== null && ProjectsRepository::canUserAccess($row, $uid, Auth::can('projects.view_all'));
        }

        return $p;
    }

    /** Attaches a file once per source id. $path '' = the export has only its name. @return bool false = already attached */
    public function attach(string $table, int $ownerId, string $extId, string $path, string $name): bool
    {
        if (isset($this->extIds($table, $ownerId)[$extId])) {
            return false;
        }
        $image = $path !== ''
            ? strpos((string)(new finfo(FILEINFO_MIME_TYPE))->file($path), 'image/') === 0
            : preg_match('/\.(jpe?g|png|webp|gif)$/i', $name) === 1;
        MediaUpload::original($table, $ownerId, $image ? 'image' : 'file', $path, $name, $this->uid, ['ext' => $extId]);

        return true;
    }

    /** A file the owner sends with a message. @return int attachment id */
    public function add(int $messageId, string $path, string $name, bool $image): int
    {
        return MediaUpload::original(self::MESSAGE, $messageId, $image ? 'image' : 'file', $path, $name, $this->uid);
    }

    /** One more owner for a stored file. @return int attachment id */
    public function duplicate(int $id, int $messageId): int
    {
        $st = Database::pdo()->prepare(
            'SELECT KIND kind, STORAGE_PATH storage_path, THUMB_PATH thumb_path, MIME mime, BYTES bytes, WIDTH width, HEIGHT height, SHA256 sha256, ORIGINAL_NAME original_name
             FROM base_media_attachments WHERE ID = ? AND ID_AUTHOR = ? AND VISIBILITY = 2'
        );
        $st->execute([$id, $this->uid]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($r)) {
            throw new InvalidArgumentException(t('memory.err.not_found'));
        }

        return MediaAttachmentsRepository::create($r + ['id_author' => $this->uid, 'owner_table' => self::MESSAGE, 'owner_id' => $messageId, 'visibility' => MediaAttachmentsRepository::OWNER_ONLY, 'public_token' => null]);
    }

    /** @return array<string,true> source ids already attached; without a table, anywhere */
    public function extIds(string $table = '', int $ownerId = 0): array
    {
        $sql = 'SELECT META_JSON FROM base_media_attachments WHERE ID_AUTHOR = ? AND VISIBILITY = 2';
        $args = [$this->uid];
        if ($table !== '') {
            $sql .= ' AND OWNER_TABLE = ? AND OWNER_ID = ?';
            array_push($args, $table, $ownerId);
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $j) {
            $ext = (string)(json_decode((string)$j, true)['ext'] ?? '');
            if ($ext !== '') {
                $out[$ext] = true;
            }
        }

        return $out;
    }

    /** @return list<array<string,mixed>> rows of all messages of a chat */
    private function chatRows(int $chatId): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT a.* FROM base_mem_messages m JOIN base_media_attachments a ON a.OWNER_TABLE = 'base_mem_messages' AND a.OWNER_ID = m.ID
             WHERE m.CHAT_ID = ? AND m.OWNER_USER_ID = ? ORDER BY a.ID"
        );
        $st->execute([$chatId, $this->uid]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return list<array<string,mixed>> */
    private function rows(string $table, int $ownerId): array
    {
        if (!self::ready()) {
            return [];
        }
        $st = Database::pdo()->prepare('SELECT * FROM base_media_attachments WHERE OWNER_TABLE = ? AND OWNER_ID = ? AND ID_AUTHOR = ? AND VISIBILITY = 2 ORDER BY ORIGINAL_NAME, ID');
        $st->execute([$table, $ownerId, $this->uid]);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<int,list<array<string,mixed>>> by message id */
    public function ofChat(int $chatId): array
    {
        $out = [];
        foreach ($this->chatRows($chatId) as $r) {
            $out[(int)$r['OWNER_ID']][] = self::view($r);
        }

        return $out;
    }

    /** Files of a project or of the import itself. @return list<array<string,mixed>> */
    public function of(string $table, int $ownerId): array
    {
        return array_map([self::class, 'view'], $this->rows($table, $ownerId));
    }

    /** @param array<string,mixed> $r @return array<string,mixed> url '' = the file is absent from the export */
    private static function view(array $r): array
    {
        $id = (int)$r['ID'];
        $missing = (string)$r['STORAGE_PATH'] === '';

        return [
            'name' => (string)$r['ORIGINAL_NAME'],
            'mime' => (string)$r['MIME'],
            'bytes' => (int)$r['BYTES'],
            'url' => $missing ? '' : '/media/file/' . $id,
            'thumb' => $missing || (string)$r['THUMB_PATH'] === '' ? '' : '/media/thumb/' . $id,
        ];
    }

    /** @return list<int> */
    public function idsOfChat(int $chatId): array
    {
        return array_map('intval', array_column($this->chatRows($chatId), 'ID'));
    }

    /** @return list<int> */
    public function idsOf(string $table, int $ownerId): array
    {
        return array_map('intval', array_column($this->rows($table, $ownerId), 'ID'));
    }

    /** @param list<int> $ids */
    public function delete(array $ids): void
    {
        foreach (array_chunk($ids, 200) as $part) {
            MediaAttachmentsRepository::deleteByIds($part, true);
            if (Database::tableExists('base_mem_files')) {
                Database::pdo()->prepare('DELETE FROM base_mem_files WHERE OWNER_USER_ID = ? AND ATTACHMENT_ID IN (' . implode(',', array_map('intval', $part)) . ')')->execute([$this->uid]);
            }
        }
    }

    /** @return array{files:int,missing:int,stored:int,bytes:int} stored = different originals on disk */
    public function stats(): array
    {
        if (!self::ready()) {
            return ['files' => 0, 'missing' => 0, 'stored' => 0, 'bytes' => 0];
        }
        $st = Database::pdo()->prepare(
            "SELECT SUM(n) files, SUM(IF(SHA256 = '', n, 0)) missing, SUM(SHA256 <> '') `stored`, SUM(IF(SHA256 = '', 0, b)) bytes
             FROM (SELECT SHA256, COUNT(*) n, MAX(BYTES) b FROM base_media_attachments WHERE ID_AUTHOR = ? AND VISIBILITY = 2 GROUP BY SHA256) x"
        );
        $st->execute([$this->uid]);

        return array_map('intval', $st->fetch(PDO::FETCH_ASSOC));
    }
}
