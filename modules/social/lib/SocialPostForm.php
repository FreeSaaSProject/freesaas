<?php
declare(strict_types=1);

/** Editor form payload → post data. One parser for save (post_edit) and unsaved preview. */
final class SocialPostForm
{
    /**
     * @param array<string,mixed> $in typically $_POST
     * @return array<string,mixed> keys as accepted by SocialPostsRepository::create/update
     */
    public static function fromRequest(array $in): array
    {
        $publishAtRaw = trim((string)($in['publish_at'] ?? ''));
        $publishAt = 0;
        if ($publishAtRaw !== '') {
            $publishAt = ctype_digit($publishAtRaw) ? (int)$publishAtRaw : (int)strtotime($publishAtRaw);
        }
        $media = [];
        $assetIds = array_filter(array_map('intval', explode(',', (string)($in['asset_ids'] ?? ''))));
        $mediaIds = array_filter(array_map('intval', explode(',', (string)($in['media_attachment_ids'] ?? ''))));
        $sort = 0;
        foreach ($mediaIds as $mid) {
            $media[] = ['media_attachment_id' => $mid, 'asset_id' => 0, 'sort' => $sort++];
        }
        foreach ($assetIds as $aid) {
            $media[] = ['media_attachment_id' => 0, 'asset_id' => $aid, 'sort' => $sort++];
        }

        return [
            'material_id' => (int)($in['material_id'] ?? 0),
            'channel_id' => (int)($in['channel_id'] ?? 0),
            'locale' => (string)($in['locale'] ?? ''),
            'format' => (string)($in['format'] ?? 'text'),
            'title' => (string)($in['title'] ?? ''),
            'author_name' => (string)($in['author_name'] ?? ''),
            'body' => (string)($in['body'] ?? ''),
            'html_body' => (string)($in['html_body'] ?? ''),
            'seo_title' => (string)($in['seo_title'] ?? ''),
            'seo_description' => (string)($in['seo_description'] ?? ''),
            'slug' => (string)($in['slug'] ?? ''),
            'content_status' => (string)($in['content_status'] ?? 'draft'),
            'publish_at' => $publishAt,
            'timezone' => (string)($in['timezone'] ?? 'UTC'),
            'utm_source' => (string)($in['utm_source'] ?? ''),
            'utm_medium' => (string)($in['utm_medium'] ?? ''),
            'utm_campaign' => (string)($in['utm_campaign'] ?? ''),
            'hashtag_ids' => array_map('intval', (array)($in['hashtag_ids'] ?? [])),
            'media' => $media,
        ];
    }
}
