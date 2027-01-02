<?php
declare(strict_types=1);

/** Owner-only photos of personal messages. */
final class MessagesPhotos
{
    public const OWNER = 'base_messages_items';
    private const MAX_BYTES = 6000000;
    private static bool $registered = false;

    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        if (!class_exists('MediaOwners', false) || !class_exists('MediaUpload', false) || !method_exists('MediaUpload', 'original')) {
            return;
        }
        self::$registered = true;
        MediaOwners::register(self::OWNER, [
            'kinds' => ['image', 'file'],
            'visibility' => 'private',
            'allow_public' => false,
            'owner_only' => true,
        ]);
        EventBus::on('media.owner.acl', [self::class, 'acl']);
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public static function acl(array $payload): array
    {
        if ((string)($payload['owner_table'] ?? '') !== self::OWNER) {
            return $payload;
        }
        $uid = Auth::userId();
        $id = (int)($payload['owner_id'] ?? 0);
        $st = Database::pdo()->prepare('SELECT USER_ID FROM base_messages_items WHERE ID = ? LIMIT 1');
        $st->execute([$id]);
        $owner = (int)$st->fetchColumn();
        $payload['allowed'] = $uid > 0
            && Auth::can('messages.view')
            && $owner > 0
            && MessagesOwner::canOpenMailbox($uid, $owner);
        return $payload;
    }

    public static function ready(): bool
    {
        self::register();
        return class_exists('MediaUpload', false)
            && method_exists('MediaUpload', 'original')
            && class_exists('MediaOwners', false)
            && MediaOwners::isOwnerOnly(self::OWNER)
            && Database::columnExists('base_messages_attachments', 'MEDIA_ID');
    }

    /**
     * @param list<array<string,mixed>> $attachments
     */
    public static function apply(int $userId, int $messageId, array $attachments): void
    {
        if ($userId < 1 || $messageId < 1 || $attachments === [] || !Database::tableExists('base_messages_attachments')) {
            return;
        }
        $hasExt = Database::columnExists('base_messages_attachments', 'EXT_ID');
        foreach ($attachments as $att) {
            if (!is_array($att)) {
                continue;
            }
            $kind = mb_substr(trim((string)($att['kind'] ?? 'file')), 0, 32, 'UTF-8');
            if ($kind === '') {
                $kind = 'file';
            }
            $ext = mb_substr(trim((string)($att['ext_id'] ?? $att['photo_id'] ?? '')), 0, 128, 'UTF-8');
            $name = mb_substr(trim((string)($att['name'] ?? ($kind === 'photo' ? 'photo.jpg' : ''))), 0, 190, 'UTF-8');
            $mime = mb_substr(trim((string)($att['mime'] ?? '')), 0, 120, 'UTF-8');
            $rowId = self::existingId($userId, $messageId, $ext, $hasExt);
            if ($rowId < 1) {
                if ($hasExt) {
                    Database::pdo()->prepare(
                        'INSERT INTO base_messages_attachments (USER_ID, MESSAGE_ID, EXT_ID, KIND, NAME, MIME, SIZE) VALUES (?, ?, ?, ?, ?, ?, ?)'
                    )->execute([$userId, $messageId, $ext, $kind, $name, $mime, max(0, (int)($att['size'] ?? 0))]);
                } else {
                    Database::pdo()->prepare(
                        'INSERT INTO base_messages_attachments (USER_ID, MESSAGE_ID, KIND, NAME, MIME, SIZE) VALUES (?, ?, ?, ?, ?, ?)'
                    )->execute([$userId, $messageId, $kind, $name, $mime, max(0, (int)($att['size'] ?? 0))]);
                }
                $rowId = (int)Database::pdo()->lastInsertId();
            }
            $raw = (string)($att['data_base64'] ?? '');
            if ($raw === '' || !self::ready()) {
                continue;
            }
            $have = Database::pdo()->prepare('SELECT MEDIA_ID FROM base_messages_attachments WHERE ID = ? AND USER_ID = ? LIMIT 1');
            $have->execute([$rowId, $userId]);
            if ((int)$have->fetchColumn() > 0) {
                continue;
            }
            $bytes = base64_decode($raw, true);
            if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
                continue;
            }
            $tmp = tempnam(sys_get_temp_dir(), 'msgp');
            if ($tmp === false) {
                continue;
            }
            try {
                if (file_put_contents($tmp, $bytes) === false) {
                    continue;
                }
                $mediaId = MediaUpload::original(self::OWNER, $messageId, 'image', $tmp, $name !== '' ? $name : 'photo.jpg', $userId);
                Database::pdo()->prepare(
                    'UPDATE base_messages_attachments SET MEDIA_ID = ?, SIZE = ?, MIME = IF(MIME = ?, ?, MIME) WHERE ID = ? AND USER_ID = ?'
                )->execute([$mediaId, strlen($bytes), '', $mime, $rowId, $userId]);
            } catch (Throwable $e) {
                continue;
            } finally {
                @unlink($tmp);
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $messages
     * @return list<array<string,mixed>>
     */
    public static function withMessages(int $userId, array $messages): array
    {
        $ids = [];
        foreach ($messages as $message) {
            $id = (int)($message['ID'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $byMessage = self::forMessages($userId, $ids);
        foreach ($messages as &$message) {
            $message['photos'] = $byMessage[(int)($message['ID'] ?? 0)] ?? [];
        }
        unset($message);
        return $messages;
    }

    /**
     * @param list<int> $messageIds
     * @return array<int,list<array<string,mixed>>>
     */
    public static function forMessages(int $userId, array $messageIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
        if ($userId < 1 || $ids === [] || !Database::columnExists('base_messages_attachments', 'MEDIA_ID')) {
            return [];
        }
        $in = implode(',', $ids);
        $st = Database::pdo()->prepare(
            "SELECT ID, MESSAGE_ID, KIND, NAME, MIME, MEDIA_ID
             FROM base_messages_attachments
             WHERE USER_ID = ? AND MESSAGE_ID IN ($in) AND MEDIA_ID > 0
             ORDER BY ID"
        );
        $st->execute([$userId]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int)$row['MESSAGE_ID']][] = [
                'id' => (int)$row['ID'],
                'kind' => (string)$row['KIND'],
                'name' => (string)$row['NAME'],
                'mime' => (string)$row['MIME'],
                'url' => '/messages/photo/' . (int)$row['ID'],
            ];
        }
        return $out;
    }

    /** @return array<string,mixed>|null */
    public static function owned(int $userId, int $attachmentId): ?array
    {
        if ($userId < 1 || $attachmentId < 1 || !Database::columnExists('base_messages_attachments', 'MEDIA_ID')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT a.ID, a.MESSAGE_ID, a.NAME, a.MIME, a.MEDIA_ID, i.USER_ID
             FROM base_messages_attachments a
             INNER JOIN base_messages_items i ON i.ID = a.MESSAGE_ID
             WHERE a.ID = ? AND a.USER_ID = ? AND i.USER_ID = ? AND a.MEDIA_ID > 0
             LIMIT 1'
        );
        $st->execute([$attachmentId, $userId, $userId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public static function filePath(array $row, bool $thumb): string
    {
        if (!self::ready()) {
            return '';
        }
        $media = MediaAttachmentsRepository::find((int)$row['MEDIA_ID']);
        if ($media === null || (string)($media['owner_table'] ?? '') !== self::OWNER) {
            return '';
        }
        $rel = $thumb ? (string)($media['thumb_path'] ?? '') : '';
        if ($rel === '') {
            $rel = (string)($media['storage_path'] ?? '');
        }
        if ($rel === '') {
            return '';
        }
        return MediaStore::make()->materialize($rel);
    }

    /** Reduced JPEG data URI for a model, or empty. */
    public static function modelImage(array $row): string
    {
        $path = self::filePath($row, false);
        if ($path === '' || !is_file($path)) {
            return '';
        }
        $raw = (string)file_get_contents($path);
        if ($raw === '') {
            return '';
        }
        if (!function_exists('imagecreatefromstring')) {
            return strlen($raw) <= 900000 ? 'data:image/jpeg;base64,' . base64_encode($raw) : '';
        }
        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return '';
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $max = 1280;
        if ($w > $max || $h > $max) {
            $scale = min($max / max(1, $w), $max / max(1, $h));
            $nw = max(1, (int)round($w * $scale));
            $nh = max(1, (int)round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            if ($dst === false) {
                return '';
            }
            imagecopyresampled($dst, $img, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $img = $dst;
        }
        ob_start();
        imagejpeg($img, null, 82);
        $jpeg = (string)ob_get_clean();
        return $jpeg !== '' ? 'data:image/jpeg;base64,' . base64_encode($jpeg) : '';
    }

    public static function dropMessages(int $userId, array $messageIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $messageIds))));
        if ($userId < 1 || $ids === [] || !self::ready()) {
            return;
        }
        $in = implode(',', $ids);
        $st = Database::pdo()->query(
            "SELECT MEDIA_ID FROM base_messages_attachments WHERE USER_ID = {$userId} AND MESSAGE_ID IN ($in) AND MEDIA_ID > 0"
        );
        $mediaIds = [];
        foreach ($st ? ($st->fetchAll(PDO::FETCH_COLUMN) ?: []) : [] as $id) {
            $mediaIds[] = (int)$id;
        }
        if ($mediaIds !== []) {
            MediaAttachmentsRepository::deleteByIds($mediaIds, true);
        }
    }

    /** @param array<string,mixed> $row @return list<array<string,mixed>> */
    public static function fromWorker(array $row): array
    {
        $out = [];
        foreach (is_array($row['attachments'] ?? null) ? $row['attachments'] : [] as $att) {
            if (is_array($att)) {
                $out[] = $att;
            }
        }
        if ($out === [] && !empty($row['hasAttachment'])) {
            $out[] = ['kind' => 'file', 'name' => ''];
        }
        return $out;
    }

    private static function existingId(int $userId, int $messageId, string $ext, bool $hasExt): int
    {
        if ($hasExt && $ext !== '') {
            $st = Database::pdo()->prepare(
                'SELECT ID FROM base_messages_attachments WHERE USER_ID = ? AND MESSAGE_ID = ? AND EXT_ID = ? LIMIT 1'
            );
            $st->execute([$userId, $messageId, $ext]);
            return (int)$st->fetchColumn();
        }
        if ($ext === '' && !$hasExt) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID FROM base_messages_attachments WHERE USER_ID = ? AND MESSAGE_ID = ? AND MEDIA_ID = 0 ORDER BY ID LIMIT 1'
        );
        if (!Database::columnExists('base_messages_attachments', 'MEDIA_ID')) {
            return 0;
        }
        $st->execute([$userId, $messageId]);
        return (int)$st->fetchColumn();
    }
}
