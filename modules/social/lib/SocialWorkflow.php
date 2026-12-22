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
        // Explicit errors instead of silently changing only the post date.
        SocialOutboxRepository::assertNotInFlight($postId);
        if (SocialOutboxRepository::unsentForPost($postId) === [] && SocialOutboxRepository::hasSent($postId)) {
            throw SocialScheduleException::alreadySent(0);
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

        try {
            return SocialOutboxRepository::enqueueFromPost($postId);
        } catch (SocialScheduleException $e) {
            self::restorePost($post);
            throw $e;
        }
    }

    /**
     * Staff edit of a post (editor, social.posts.update). Keeps the unsent outbox row consistent:
     * - publish_at change → row moves (syncSchedule), payload refreshed too;
     * - delivered content change (text, title, links/UTM, hashtags, images, channel) → snapshot and
     *   revision refreshed, date kept (syncPayload);
     * - delivery already started (claiming/sending) → refused up front, nothing is written;
     * - `sent` rows are history: the card stays editable, the rows are never changed.
     *
     * @param array<string,mixed> $data
     * @throws SocialScheduleException
     */
    public static function updatePost(int $postId, array $data): void
    {
        $before = SocialPostsRepository::find($postId);
        if ($before === null) {
            throw new InvalidArgumentException('post not found');
        }
        $moves = array_key_exists('publish_at', $data) && (int)$data['publish_at'] !== (int)$before['publish_at'];
        $contentChanged = SocialPostsRepository::deliveryFingerprint($before)
            !== SocialPostsRepository::deliveryFingerprintAfter($before, $data);
        if ($moves || $contentChanged) {
            SocialOutboxRepository::assertNotInFlight($postId);
        }
        if ($moves && (int)$data['publish_at'] < 1 && SocialOutboxRepository::unsentForPost($postId) !== []) {
            throw new InvalidArgumentException(t('social.err.schedule_clear'));
        }
        SocialPostsRepository::update($postId, $data);
        if (!$moves && !$contentChanged) {
            return;
        }
        try {
            if ($moves) {
                SocialOutboxRepository::syncSchedule($postId);
            } else {
                SocialOutboxRepository::syncPayload($postId);
            }
        } catch (SocialScheduleException $e) {
            if ($moves) {
                self::restorePost($before);
            }
            throw $e;
        }
    }

    /**
     * Cancel a scheduled publication: unsent outbox rows are cancelled, the post goes back to draft.
     *
     * @return int cancelled outbox rows
     * @throws SocialScheduleException delivery started / already sent
     */
    public static function unschedulePost(int $postId): int
    {
        $post = SocialPostsRepository::find($postId);
        if ($post === null) {
            throw new InvalidArgumentException('post not found');
        }
        $cancelled = SocialOutboxRepository::cancelUnsent($postId);
        if ($cancelled === 0 && SocialOutboxRepository::hasSent($postId)) {
            throw SocialScheduleException::alreadySent(0);
        }
        if ($cancelled > 0 || (string)$post['content_status'] === 'scheduled') {
            SocialPostsRepository::update($postId, ['content_status' => 'draft']);
        }
        SocialJournal::log('post.unschedule', 'post', $postId, ['cancelled' => $cancelled]);

        return $cancelled;
    }

    /** @param array<string,mixed> $before post row as it was before a schedule change */
    private static function restorePost(array $before): void
    {
        SocialPostsRepository::update((int)$before['id'], [
            'publish_at' => (int)$before['publish_at'],
            'content_status' => (string)$before['content_status'],
        ]);
    }

    public static function publishNow(int $postId): int
    {
        $before = SocialPostsRepository::find($postId);
        if ($before === null) {
            throw new InvalidArgumentException('post not found');
        }
        SocialOutboxRepository::assertNotInFlight($postId);
        SocialPostsRepository::update($postId, [
            'publish_at' => time(),
            'content_status' => 'scheduled',
        ]);
        try {
            $outboxId = SocialOutboxRepository::enqueueFromPost($postId, true);
        } catch (SocialScheduleException $e) {
            self::restorePost($before);
            throw $e;
        }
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
