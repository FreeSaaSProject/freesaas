<?php
declare(strict_types=1);

/**
 * Publication preview: what a post will look like in its channel BEFORE it is placed or queued.
 *
 * Read-only by construction — no post/outbox/status/date writes, no channel calls. The post may be a
 * draft, scheduled, or an unsaved editor candidate (`$data` overrides saved fields). Per-driver output
 * comes from publishers implementing SocialPreviewable, built with the same code as publish().
 */
final class SocialPreview
{
    /**
     * @param array<string,mixed> $data unsaved field overrides (same keys as SocialPostForm::fromRequest)
     * @return array<string,mixed>
     */
    public static function forPost(int $postId, array $data = []): array
    {
        if ($postId > 0 && SocialPostsRepository::find($postId) === null) {
            throw new InvalidArgumentException('post not found');
        }
        $post = SocialPostsRepository::previewCandidate($postId, $data);
        $base = [
            'ok' => true,
            'supported' => false,
            'post' => [
                'id' => $postId,
                'title' => (string)$post['title'],
                'content_status' => (string)$post['content_status'],
                'unsaved' => $data !== [],
            ],
            'channel' => null,
            'driver' => '',
            'mode' => 'none',
            'title' => '',
            'html' => '',
            'warnings' => [],
            'facts' => [],
        ];
        $channel = SocialChannelsRepository::find((int)$post['channel_id']);
        if ($channel === null) {
            $base['warnings'][] = t('social.preview.no_channel');

            return $base;
        }
        $driver = (string)$channel['driver'];
        $base['driver'] = $driver;
        $base['channel'] = ['id' => (int)$channel['id'], 'name' => (string)$channel['name'], 'driver' => $driver];
        $publisher = SocialPublisherRegistry::get($driver);
        if (!$publisher instanceof SocialPreviewable) {
            $base['warnings'][] = t('social.preview.unsupported', ['driver' => $driver]);

            return $base;
        }
        $r = $publisher->preview(SocialPostsRepository::snapshotFrom($post));
        if (($r['mode'] ?? '') === 'frame') {
            $r['html'] = self::hardenFrame((string)$r['html']);
        }

        return array_merge($base, $r, ['supported' => true]);
    }

    /**
     * Render a preview fragment from modules/social/views/preview/<name>.php.
     *
     * @param array<string,mixed> $data
     */
    public static function capture(string $name, array $data = []): string
    {
        $file = base_path('modules/social/views/preview/' . preg_replace('/[^a-z0-9_]/i', '', $name) . '.php');
        if (!is_file($file)) {
            return '';
        }
        extract($data, EXTR_SKIP);
        ob_start();
        require $file;

        return (string)ob_get_clean();
    }

    /** A preview document must never be indexable, canonical for the real URL, or navigate away. */
    private static function hardenFrame(string $html): string
    {
        $html = preg_replace('#<link\b[^>]*\brel=["\']canonical["\'][^>]*>\s*#i', '', $html) ?? $html;
        $head = '<meta name="robots" content="noindex,nofollow,noarchive"><base target="_blank">';
        if (preg_match('#<head\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $pos = $m[0][1] + strlen($m[0][0]);

            return substr($html, 0, $pos) . $head . substr($html, $pos);
        }

        return $head . $html;
    }
}
