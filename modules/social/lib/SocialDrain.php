<?php
declare(strict_types=1);

final class SocialDrain
{
    /**
     * @return array{processed:int,sent:int,skipped:int,errors:int,message:string}
     */
    public static function run(int $limit = 20): array
    {
        $workerId = 'cron:' . gethostname() . ':' . getmypid();
        $claimed = SocialOutboxRepository::claimDue($limit, $workerId);
        $sent = 0;
        $skipped = 0;
        $errors = 0;

        foreach ($claimed as $row) {
            $result = self::processOne($row);
            if ($result === 'sent') {
                $sent++;
            } elseif ($result === 'skipped') {
                $skipped++;
            } else {
                $errors++;
            }
        }

        return [
            'processed' => count($claimed),
            'sent' => $sent,
            'skipped' => $skipped,
            'errors' => $errors,
            'message' => 'sent=' . $sent . ' skipped=' . $skipped . ' errors=' . $errors,
        ];
    }

    /**
     * @param array<string,mixed> $row
     */
    public static function processOne(array $row): string
    {
        $id = (int)$row['id'];
        $channel = SocialChannelsRepository::find((int)$row['channel_id']);
        if ($channel === null || !(int)$channel['enabled']) {
            SocialOutboxRepository::markFailed($id, 'channel missing or disabled', true, (int)$row['attempt'] + 1);

            return 'error';
        }
        $driverId = (string)$channel['driver'];
        $publisher = SocialPublisherRegistry::get($driverId);
        if ($publisher === null) {
            SocialOutboxRepository::markFailed($id, 'unknown driver: ' . $driverId, true, (int)$row['attempt'] + 1);

            return 'error';
        }

        if ($driverId === 'manual') {
            // Wait for human mark-posted.
            SocialOutboxRepository::markFailed($id, 'awaiting manual placement', false, (int)$row['attempt']);
            // Reset to pending with far next attempt so calendar stays visible but cron does not spin.
            Database::pdo()->prepare(
                "UPDATE base_social_outbox SET DELIVERY_STATUS='pending', NEXT_ATTEMPT_AT=?, LOCKED_UNTIL=0, LOCKED_BY='', DT_UPDATE=? WHERE ID=?"
            )->execute([time() + 86400, time(), $id]);

            return 'skipped';
        }

        // Ambiguous prior attempt, or sites mount already live on storefront: probe first.
        $shouldProbe = !empty($row['external_ids']['container_id'])
            || (string)$row['external_id'] !== ''
            || $driverId === 'sites';
        if ($shouldProbe) {
            $probed = $publisher->probe($row);
            if ($probed !== null && $probed->ok) {
                SocialOutboxRepository::markSent($id, $probed->toArray());
                self::markPostScheduledDone((int)$row['post_id']);

                return 'sent';
            }
        }

        $snapshot = is_array($row['payload_snapshot'] ?? null) ? $row['payload_snapshot'] : null;
        if ($snapshot === null) {
            try {
                $snapshot = SocialPostsRepository::snapshot((int)$row['post_id']);
            } catch (Throwable $e) {
                SocialOutboxRepository::markFailed($id, $e->getMessage(), true, (int)$row['attempt'] + 1);

                return 'error';
            }
        }

        $post = is_array($snapshot['post'] ?? null) ? $snapshot['post'] : [];
        $media = is_array($post['media'] ?? null) ? $post['media'] : [];
        try {
            $publisher->validate($post, $channel, $media);
        } catch (Throwable $e) {
            SocialOutboxRepository::markFailed($id, $e->getMessage(), true, (int)$row['attempt'] + 1);

            return 'error';
        }

        // Approval gate
        $mode = (string)$channel['approval_mode'];
        if ($mode === 'manual_place') {
            Database::pdo()->prepare(
                "UPDATE base_social_outbox SET DELIVERY_STATUS='pending', NEXT_ATTEMPT_AT=?, LOCKED_UNTIL=0, LOCKED_BY='', DT_UPDATE=? WHERE ID=?"
            )->execute([time() + 86400, time(), $id]);

            return 'skipped';
        }
        if ($mode === 'auto_after_approve' && (int)($post['approved_at'] ?? 0) < 1
            && (string)($post['content_status'] ?? '') !== 'approved'
            && (string)($post['content_status'] ?? '') !== 'scheduled'
        ) {
            Database::pdo()->prepare(
                "UPDATE base_social_outbox SET DELIVERY_STATUS='pending', NEXT_ATTEMPT_AT=?, LAST_ERROR=?, LOCKED_UNTIL=0, LOCKED_BY='', DT_UPDATE=? WHERE ID=?"
            )->execute([time() + 3600, 'awaiting approval', time(), $id]);

            return 'skipped';
        }

        SocialOutboxRepository::markSending($id);
        $attempt = SocialOutboxRepository::bumpAttempt($id);
        $result = $publisher->publish($row, $snapshot);
        if ($result->ok) {
            SocialOutboxRepository::markSent($id, $result->toArray());
            self::markPostScheduledDone((int)$row['post_id']);

            return 'sent';
        }
        if ($result->ambiguous) {
            SocialOutboxRepository::saveExternalIds($id, $result->externalIds, $result->externalId);
            SocialOutboxRepository::markFailed($id, $result->error !== '' ? $result->error : 'ambiguous', false, $attempt);

            return 'error';
        }
        SocialOutboxRepository::markFailed($id, $result->error !== '' ? $result->error : 'publish failed', $result->permanent, $attempt);

        return 'error';
    }

    private static function markPostScheduledDone(int $postId): void
    {
        if ($postId < 1) {
            return;
        }
        Database::pdo()->prepare(
            "UPDATE base_social_posts SET CONTENT_STATUS=IF(CONTENT_STATUS IN ('scheduled','approved','in_review','draft'), 'scheduled', CONTENT_STATUS), DT_UPDATE=? WHERE ID=?"
        )->execute([time(), $postId]);
        // Keep content_status as scheduled after delivery — UI shows outbox delivery_status for sent.
    }
}
