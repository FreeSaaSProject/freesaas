<?php
declare(strict_types=1);

/**
 * Stateless share links for the publication preview (`/social/preview/{token}`).
 *
 * token = `{post_id}-{channel_id}-{expires}-{hmac}`, hmac = HMAC-SHA256(key, "post|channel|expires").
 * The link grants read access to the saved revision of exactly one post (optionally pinned to one
 * channel) until it expires; nothing is stored, so there is no per-link revoke — keep lifetimes short.
 * Deleting the post kills its links. Unknown / forged / expired tokens are indistinguishable.
 */
final class SocialPreviewTokens
{
    public const DEFAULT_TTL_HOURS = 24;
    public const MAX_TTL_HOURS = 72;

    /**
     * @return array{post_id:int,channel_id:int,url:string,expires_at:int,ttl_hours:int}
     */
    public static function create(int $postId, int $ttlHours = 0, int $channelId = 0): array
    {
        if ($postId < 1 || SocialPostsRepository::find($postId) === null) {
            throw new InvalidArgumentException('post not found');
        }
        if ($channelId > 0 && SocialChannelsRepository::find($channelId) === null) {
            throw new InvalidArgumentException('channel not found');
        }
        $channelId = max(0, $channelId);
        $ttlHours = $ttlHours < 1 ? self::DEFAULT_TTL_HOURS : min($ttlHours, self::MAX_TTL_HOURS);
        $expires = time() + $ttlHours * 3600;
        $token = $postId . '-' . $channelId . '-' . $expires . '-' . self::sign($postId, $channelId, $expires);
        SocialJournal::log('preview.link_create', 'post', $postId, ['expires_at' => $expires, 'channel_id' => $channelId]);

        return [
            'post_id' => $postId,
            'channel_id' => $channelId,
            'url' => self::absoluteUrl($token),
            'expires_at' => $expires,
            'ttl_hours' => $ttlHours,
        ];
    }

    /**
     * Valid link for a raw token, or null (malformed / forged / expired — never says which).
     *
     * @return array{post_id:int,channel_id:int,expires_at:int}|null
     */
    public static function resolve(string $token): ?array
    {
        if (!preg_match('/^(\d{1,10})-(\d{1,10})-(\d{1,10})-([a-f0-9]{64})$/', strtolower(trim($token)), $m)) {
            return null;
        }
        $postId = (int)$m[1];
        $channelId = (int)$m[2];
        $expires = (int)$m[3];
        $now = time();
        if ($postId < 1 || $expires <= $now || $expires > $now + self::MAX_TTL_HOURS * 3600) {
            return null;
        }
        if (!hash_equals(self::sign($postId, $channelId, $expires), $m[4])) {
            return null;
        }

        return ['post_id' => $postId, 'channel_id' => $channelId, 'expires_at' => $expires];
    }

    public static function absoluteUrl(string $token): string
    {
        $path = '/social/preview/' . $token;
        $fromConfig = false;
        $host = '';
        if (class_exists('Config', false)) {
            $host = trim((string)Config::get('app', 'admin_host', ''));
            if ($host === '') {
                $host = trim((string)Config::get('app', 'public_host', ''));
            }
            $fromConfig = $host !== '';
        }
        $host = rtrim(preg_replace('#^https?://#i', '', $host) ?? '', '/');
        if ($host === '') {
            $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        }
        if ($host === '') {
            return $path;
        }
        $local = (bool)preg_match('/^(localhost|127\.|\[::1\])/i', $host);
        $https = ($fromConfig && !$local)
            || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443);

        return ($https ? 'https' : 'http') . '://' . $host . $path;
    }

    /** Key is derived from the instance salt (never rotated); purpose-bound so it cannot sign anything else. */
    private static function sign(int $postId, int $channelId, int $expires): string
    {
        $salt = (string)Config::get('salts', 'site', '');
        if ($salt === '') {
            throw new RuntimeException('salts.site is not configured');
        }
        $key = hash_hmac('sha256', 'social.preview.link.v1', $salt, true);

        return hash_hmac('sha256', $postId . '|' . $channelId . '|' . $expires, $key);
    }
}
