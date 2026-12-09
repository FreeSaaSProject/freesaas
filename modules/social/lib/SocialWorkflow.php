<?php
declare(strict_types=1);

/** High-level editorial actions used by UI and agent.ops. */
final class SocialWorkflow
{
    public static function schedulePost(int $postId, ?int $publishAt = null): int
    {
        $post = SocialPostsRepository::find($postId);
        if ($post === null) {
            throw new InvalidArgumentException('post not found');
        }
        if ((int)$post['channel_id'] < 1) {
            throw new InvalidArgumentException('channel required');
        }
        $channel = SocialChannelsRepository::find((int)$post['channel_id']);
        if ($channel === null) {
            throw new InvalidArgumentException('channel not found');
        }
        $at = $publishAt ?? (int)$post['publish_at'];
        if ($at < 1) {
            $at = time();
        }
        $status = 'scheduled';
        if ((string)$channel['approval_mode'] === 'auto_after_approve' && (int)$post['approved_at'] < 1) {
            // Keep approved gate; still enqueue but drain will wait.
            if ((string)$post['content_status'] !== 'approved') {
                $status = (string)$post['content_status'] === 'in_review' ? 'in_review' : 'draft';
            }
        }
        SocialPostsRepository::update($postId, [
            'publish_at' => $at,
            'content_status' => $status === 'draft' ? (string)$post['content_status'] : $status,
        ]);
        if ($status === 'scheduled' || (string)$channel['approval_mode'] !== 'manual_place') {
            SocialPostsRepository::update($postId, ['content_status' => 'scheduled', 'publish_at' => $at]);
        }

        return SocialOutboxRepository::enqueueFromPost($postId);
    }

    public static function publishNow(int $postId): int
    {
        SocialPostsRepository::update($postId, [
            'publish_at' => time(),
            'content_status' => 'scheduled',
        ]);
        $outboxId = SocialOutboxRepository::enqueueFromPost($postId, true);
        $row = SocialOutboxRepository::find($outboxId);
        if ($row !== null) {
            // Force due
            Database::pdo()->prepare(
                "UPDATE base_social_outbox SET PUBLISH_AT=?, NEXT_ATTEMPT_AT=0, DELIVERY_STATUS='pending', LOCKED_UNTIL=0 WHERE ID=?"
            )->execute([time(), $outboxId]);
            $row = SocialOutboxRepository::find($outboxId);
            if ($row !== null) {
                SocialDrain::processOne($row);
            }
        }

        return $outboxId;
    }

    /** Duplicate post for another locale / channel. */
    public static function adapt(int $sourcePostId, array $overrides): int
    {
        $src = SocialPostsRepository::find($sourcePostId);
        if ($src === null) {
            throw new InvalidArgumentException('post not found');
        }
        $data = [
            'material_id' => (int)$src['material_id'],
            'channel_id' => (int)($overrides['channel_id'] ?? $src['channel_id']),
            'locale' => (string)($overrides['locale'] ?? $src['locale']),
            'format' => (string)($overrides['format'] ?? $src['format']),
            'title' => (string)($overrides['title'] ?? $src['title']),
            'body' => (string)($overrides['body'] ?? $src['body']),
            'html_body' => (string)($overrides['html_body'] ?? $src['html_body']),
            'seo_title' => (string)($overrides['seo_title'] ?? $src['seo_title']),
            'seo_description' => (string)($overrides['seo_description'] ?? $src['seo_description']),
            'slug' => (string)($overrides['slug'] ?? ''),
            'content_status' => 'draft',
            'publish_at' => (int)($overrides['publish_at'] ?? 0),
            'timezone' => (string)($overrides['timezone'] ?? $src['timezone']),
            'hashtag_ids' => $overrides['hashtag_ids'] ?? $src['hashtag_ids'],
            'media' => $overrides['media'] ?? $src['media'],
            'utm_source' => (string)($overrides['utm_source'] ?? $src['utm_source']),
            'utm_medium' => (string)($overrides['utm_medium'] ?? $src['utm_medium']),
            'utm_campaign' => (string)($overrides['utm_campaign'] ?? $src['utm_campaign']),
        ];
        $id = SocialPostsRepository::create($data);
        SocialJournal::log('post.adapt', 'post', $id, ['from' => $sourcePostId]);

        return $id;
    }
}
