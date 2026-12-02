<?php
declare(strict_types=1);

/** Public URL helpers for visibility=public attachments. */
final class MediaPublic
{
    public static function newToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function isPublicRow(array $row): bool
    {
        return (int)($row['visibility'] ?? 0) === 1
            && trim((string)($row['public_token'] ?? '')) !== '';
    }

    public static function url(int $id, string $token, bool $thumb = false): string
    {
        $id = max(0, $id);
        $token = strtolower(trim($token));
        if ($id < 1 || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            return '';
        }
        $path = '/media/o/' . $id . '/' . $token;
        return $thumb ? ($path . '?thumb=1') : $path;
    }

    /**
     * @return array{public_url:?string,thumb_url:?string}
     */
    public static function urlsForRow(array $row): array
    {
        if (!self::isPublicRow($row)) {
            return ['public_url' => null, 'thumb_url' => null];
        }
        $id = (int)($row['id'] ?? 0);
        $token = (string)($row['public_token'] ?? '');
        return [
            'public_url' => self::url($id, $token, false),
            'thumb_url' => self::url($id, $token, true),
        ];
    }

    /**
     * Enrich list/item rows with public_url / thumb_url when applicable.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function enrich(array $row): array
    {
        $urls = self::urlsForRow($row);
        $row['public_url'] = $urls['public_url'];
        $row['thumb_url'] = $urls['thumb_url'];
        return $row;
    }
}
