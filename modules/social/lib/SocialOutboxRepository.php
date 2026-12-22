<?php
declare(strict_types=1);

final class SocialOutboxRepository
{
    public const STATUSES = [
        'pending', 'claiming', 'sending', 'sent', 'failed_temp', 'failed_perm', 'cancelled',
    ];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_outbox')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, POST_ID AS post_id, CHANNEL_ID AS channel_id, PUBLISH_AT AS publish_at,
                    DELIVERY_STATUS AS delivery_status, LOCKED_UNTIL AS locked_until, LOCKED_BY AS locked_by,
                    ATTEMPT AS attempt, NEXT_ATTEMPT_AT AS next_attempt_at, LAST_ERROR AS last_error,
                    EXTERNAL_ID AS external_id, EXTERNAL_IDS_JSON AS external_ids_json, EXTERNAL_URL AS external_url,
                    PAYLOAD_REVISION AS payload_revision, PAYLOAD_SNAPSHOT_JSON AS payload_snapshot_json,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update
             FROM base_social_outbox WHERE ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ? self::normalize($row) : null;
    }

    /**
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public static function list(array $filters = [], int $limit = 50): array
    {
        if (!Database::tableExists('base_social_outbox')) {
            return [];
        }
        $where = ['1=1'];
        $args = [];
        if (!empty($filters['post_id'])) {
            $where[] = 'POST_ID = ?';
            $args[] = (int)$filters['post_id'];
        }
        if (!empty($filters['channel_id'])) {
            $where[] = 'CHANNEL_ID = ?';
            $args[] = (int)$filters['channel_id'];
        }
        if (!empty($filters['delivery_status'])) {
            $where[] = 'DELIVERY_STATUS = ?';
            $args[] = (string)$filters['delivery_status'];
        } elseif (!empty($filters['exclude_sent'])) {
            $where[] = "DELIVERY_STATUS <> 'sent'";
        }
        $limit = max(1, min(200, $limit));
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, POST_ID AS post_id, CHANNEL_ID AS channel_id, PUBLISH_AT AS publish_at,
                    DELIVERY_STATUS AS delivery_status, LOCKED_UNTIL AS locked_until, LOCKED_BY AS locked_by,
                    ATTEMPT AS attempt, NEXT_ATTEMPT_AT AS next_attempt_at, LAST_ERROR AS last_error,
                    EXTERNAL_ID AS external_id, EXTERNAL_IDS_JSON AS external_ids_json, EXTERNAL_URL AS external_url,
                    PAYLOAD_REVISION AS payload_revision, PAYLOAD_SNAPSHOT_JSON AS payload_snapshot_json,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update
             FROM base_social_outbox WHERE ' . implode(' AND ', $where) . ' ORDER BY ID DESC LIMIT ' . $limit
        );
        $st->execute($args);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $out[] = self::normalize($row);
        }

        return $out;
    }

    /**
     * Outbox rows with post title/slug and channel name/driver for the operator UI.
     *
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public static function listEnriched(array $filters = [], int $limit = 50): array
    {
        $items = self::list($filters, $limit);
        if ($items === []) {
            return [];
        }
        $postIds = [];
        $channelIds = [];
        foreach ($items as $row) {
            $pid = (int)($row['post_id'] ?? 0);
            $cid = (int)($row['channel_id'] ?? 0);
            if ($pid > 0) {
                $postIds[$pid] = true;
            }
            if ($cid > 0) {
                $channelIds[$cid] = true;
            }
        }
        $posts = [];
        foreach (array_keys($postIds) as $pid) {
            $p = SocialPostsRepository::find((int)$pid);
            if ($p !== null) {
                $posts[(int)$pid] = $p;
            }
        }
        $channels = [];
        foreach (array_keys($channelIds) as $cid) {
            $ch = SocialChannelsRepository::find((int)$cid);
            if ($ch !== null) {
                $channels[(int)$cid] = $ch;
            }
        }
        foreach ($items as &$row) {
            $pid = (int)$row['post_id'];
            $cid = (int)$row['channel_id'];
            $post = $posts[$pid] ?? null;
            $ch = $channels[$cid] ?? null;
            $row['post_title'] = $post !== null ? (string)($post['title'] ?? '') : '';
            $row['post_slug'] = $post !== null ? (string)($post['slug'] ?? '') : '';
            $row['channel_name'] = $ch !== null ? (string)($ch['name'] ?? '') : '';
            $row['channel_driver'] = $ch !== null ? (string)($ch['driver'] ?? '') : '';
            $row['channel_approval_mode'] = $ch !== null ? (string)($ch['approval_mode'] ?? '') : '';
            $row['mount_hint'] = '';
            if ($ch !== null && (string)($ch['driver'] ?? '') === 'sites' && $post !== null) {
                $settings = is_array($ch['settings'] ?? null) ? $ch['settings'] : [];
                $mode = strtolower(trim((string)($settings['mode'] ?? 'mount')));
                if ($mode !== 'cms') {
                    $prefix = trim((string)($settings['url_prefix'] ?? '/blog'), '/');
                    $slug = trim((string)($post['slug'] ?? ''), '/');
                    if ($slug !== '') {
                        $row['mount_hint'] = ($prefix === '' ? '' : '/' . $prefix) . '/' . $slug . '/';
                        if ($row['mount_hint'] !== '' && ($row['mount_hint'][0] ?? '') !== '/') {
                            $row['mount_hint'] = '/' . $row['mount_hint'];
                        }
                    }
                }
            }
        }
        unset($row);

        return $items;
    }

    public static function enqueueFromPost(int $postId, bool $force = false): int
    {
        $post = SocialPostsRepository::find($postId);
        if ($post === null) {
            throw new InvalidArgumentException('post not found');
        }
        $channelId = (int)$post['channel_id'];
        if ($channelId < 1) {
            throw new InvalidArgumentException('post has no channel');
        }
        // Single schedule mechanism: an unsent row is moved, never duplicated (also for publish now).
        $synced = self::syncSchedule($postId);
        if ($synced !== null) {
            return $synced;
        }
        $snapshot = SocialPostsRepository::snapshot($postId);
        $publishAt = (int)$post['publish_at'];
        if ($publishAt < 1) {
            $publishAt = time();
        }
        $now = time();
        if (!$force) {
            foreach (self::list(['post_id' => $postId, 'channel_id' => $channelId], 5) as $ex) {
                if ((string)$ex['delivery_status'] === 'sent') {
                    return (int)$ex['id'];
                }
            }
        }
        Database::pdo()->prepare(
            'INSERT INTO base_social_outbox
                (POST_ID, CHANNEL_ID, PUBLISH_AT, DELIVERY_STATUS, LOCKED_UNTIL, LOCKED_BY, ATTEMPT,
                 NEXT_ATTEMPT_AT, LAST_ERROR, EXTERNAL_ID, EXTERNAL_IDS_JSON, EXTERNAL_URL,
                 PAYLOAD_REVISION, PAYLOAD_SNAPSHOT_JSON, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,0,\'\',0,0,\'\',\'\',NULL,\'\',?,?,?,?)'
        )->execute([
            $postId,
            $channelId,
            $publishAt,
            'pending',
            (int)$snapshot['revision'],
            json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            $now,
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        SocialJournal::log('outbox.enqueue', 'outbox', $id, ['post_id' => $postId, 'channel_id' => $channelId]);

        return $id;
    }

    /** Rows a worker already took (delivery started): schedule must not change. */
    private const IN_FLIGHT = ['claiming', 'sending'];

    /** Rows not yet delivered and not held by a worker: schedule may move or be cancelled. */
    private const UNSENT = ['pending', 'failed_temp'];

    /**
     * @throws SocialScheduleException when delivery of this post has already started
     */
    public static function assertNotInFlight(int $postId): void
    {
        foreach (self::list(['post_id' => $postId], 50) as $row) {
            if (in_array((string)$row['delivery_status'], self::IN_FLIGHT, true)) {
                throw SocialScheduleException::inFlight((int)$row['id']);
            }
        }
    }

    /** @return list<array<string,mixed>> unsent (pending / failed_temp) rows of the post, newest first */
    public static function unsentForPost(int $postId): array
    {
        return array_values(array_filter(
            self::list(['post_id' => $postId], 50),
            static fn (array $r): bool => in_array((string)$r['delivery_status'], self::UNSENT, true)
        ));
    }

    public static function hasSent(int $postId): bool
    {
        foreach (self::list(['post_id' => $postId, 'delivery_status' => 'sent'], 1) as $_) {
            return true;
        }

        return false;
    }

    /**
     * The one place that moves a schedule: align the post's unsent outbox row with the post's
     * current publish_at (and refresh its payload snapshot). Extra unsent rows are cancelled so a
     * post never keeps two competing schedules.
     *
     * @return int|null outbox id, or null when the post has no unsent row
     * @throws SocialScheduleException when delivery already started
     */
    public static function syncSchedule(int $postId): ?int
    {
        $post = SocialPostsRepository::find($postId);
        if ($post === null) {
            throw new InvalidArgumentException('post not found');
        }
        self::assertNotInFlight($postId);
        $unsent = self::unsentForPost($postId);
        if ($unsent === []) {
            return null;
        }
        $keep = (int)$unsent[0]['id'];
        $publishAt = (int)$post['publish_at'];
        if ($publishAt < 1) {
            $publishAt = time();
        }
        $snapshot = SocialPostsRepository::snapshot($postId);
        $now = time();
        Database::pdo()->prepare(
            "UPDATE base_social_outbox
             SET CHANNEL_ID=?, PUBLISH_AT=?, NEXT_ATTEMPT_AT=0, DELIVERY_STATUS='pending', LAST_ERROR='',
                 PAYLOAD_REVISION=?, PAYLOAD_SNAPSHOT_JSON=?, DT_UPDATE=?
             WHERE ID=? AND DELIVERY_STATUS IN ('pending','failed_temp')"
        )->execute([
            (int)$post['channel_id'],
            $publishAt,
            (int)$snapshot['revision'],
            json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            $now,
            $keep,
        ]);
        // rowCount() can be 0 when nothing changed; the status decides whether a worker took the row.
        $after = self::find($keep);
        if ($after === null || in_array((string)$after['delivery_status'], self::IN_FLIGHT, true)) {
            throw SocialScheduleException::inFlight($keep);
        }
        foreach (array_slice($unsent, 1) as $dup) {
            self::cancelRow((int)$dup['id']);
        }
        SocialJournal::log('outbox.reschedule', 'outbox', $keep, ['publish_at' => $publishAt]);

        return $keep;
    }

    /**
     * Refresh payload snapshot + revision of the post's unsent row, keeping its date, status and
     * retry gate. `sent` rows are never touched (delivery history is immutable).
     *
     * @return int|null outbox id, or null when the post has no unsent row
     * @throws SocialScheduleException when delivery already started
     */
    public static function syncPayload(int $postId): ?int
    {
        self::assertNotInFlight($postId);
        $unsent = self::unsentForPost($postId);
        if ($unsent === []) {
            return null;
        }
        $id = (int)$unsent[0]['id'];
        $snapshot = SocialPostsRepository::snapshot($postId);
        Database::pdo()->prepare(
            "UPDATE base_social_outbox SET PAYLOAD_REVISION=?, PAYLOAD_SNAPSHOT_JSON=?, DT_UPDATE=?
             WHERE ID=? AND DELIVERY_STATUS IN ('pending','failed_temp')"
        )->execute([(int)$snapshot['revision'], json_encode($snapshot, JSON_UNESCAPED_UNICODE), time(), $id]);
        $after = self::find($id);
        if ($after === null || in_array((string)$after['delivery_status'], self::IN_FLIGHT, true)) {
            throw SocialScheduleException::inFlight($id);
        }
        SocialJournal::log('outbox.payload_sync', 'outbox', $id, ['revision' => (int)$snapshot['revision']]);

        return $id;
    }

    /**
     * Cancel every unsent row of the post.
     *
     * @return int number of cancelled rows
     * @throws SocialScheduleException when delivery already started
     */
    public static function cancelUnsent(int $postId): int
    {
        self::assertNotInFlight($postId);
        $n = 0;
        foreach (self::unsentForPost($postId) as $row) {
            if (!self::cancelRow((int)$row['id'])) {
                throw SocialScheduleException::inFlight((int)$row['id']);
            }
            $n++;
        }

        return $n;
    }

    private static function cancelRow(int $id): bool
    {
        $st = Database::pdo()->prepare(
            "UPDATE base_social_outbox
             SET DELIVERY_STATUS='cancelled', LOCKED_UNTIL=0, LOCKED_BY='', NEXT_ATTEMPT_AT=0, DT_UPDATE=?
             WHERE ID=? AND DELIVERY_STATUS IN ('pending','failed_temp')"
        );
        $st->execute([time(), $id]);
        if ($st->rowCount() < 1) {
            return false;
        }
        SocialJournal::log('outbox.cancel', 'outbox', $id, []);

        return true;
    }

    /**
     * Claim due rows with lease.
     *
     * @return list<array<string,mixed>>
     */
    public static function claimDue(int $limit, string $workerId, int $leaseSeconds = 120): array
    {
        if (!Database::tableExists('base_social_outbox')) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $now = time();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $st = $pdo->prepare(
                "SELECT ID FROM base_social_outbox
                 WHERE DELIVERY_STATUS IN ('pending','failed_temp')
                   AND PUBLISH_AT <= ?
                   AND NEXT_ATTEMPT_AT <= ?
                   AND (LOCKED_UNTIL = 0 OR LOCKED_UNTIL < ?)
                 ORDER BY PUBLISH_AT ASC, ID ASC
                 LIMIT {$limit}
                 FOR UPDATE"
            );
            $st->execute([$now, $now, $now]);
            $ids = [];
            while ($id = $st->fetchColumn()) {
                $ids[] = (int)$id;
            }
            $claimed = [];
            $upd = $pdo->prepare(
                "UPDATE base_social_outbox SET DELIVERY_STATUS='claiming', LOCKED_UNTIL=?, LOCKED_BY=?, DT_UPDATE=? WHERE ID=?"
            );
            foreach ($ids as $id) {
                $upd->execute([$now + $leaseSeconds, substr($workerId, 0, 64), $now, $id]);
                $row = self::find($id);
                if ($row !== null) {
                    $claimed[] = $row;
                }
            }
            $pdo->commit();

            return $claimed;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function markSending(int $id): void
    {
        Database::pdo()->prepare(
            "UPDATE base_social_outbox SET DELIVERY_STATUS='sending', DT_UPDATE=? WHERE ID=?"
        )->execute([time(), $id]);
    }

    /** @param array<string,mixed> $result */
    public static function markSent(int $id, array $result): void
    {
        $idsJson = null;
        if (!empty($result['external_ids']) && is_array($result['external_ids'])) {
            $idsJson = json_encode($result['external_ids'], JSON_UNESCAPED_UNICODE);
        }
        Database::pdo()->prepare(
            "UPDATE base_social_outbox SET
                DELIVERY_STATUS='sent', LOCKED_UNTIL=0, LOCKED_BY='', LAST_ERROR='',
                EXTERNAL_ID=?, EXTERNAL_IDS_JSON=?, EXTERNAL_URL=?, DT_UPDATE=?
             WHERE ID=?"
        )->execute([
            substr((string)($result['external_id'] ?? ''), 0, 255),
            $idsJson,
            substr((string)($result['external_url'] ?? ''), 0, 512),
            time(),
            $id,
        ]);
        SocialJournal::log('outbox.sent', 'outbox', $id, [
            'external_id' => (string)($result['external_id'] ?? ''),
        ]);
    }

    public static function markFailed(int $id, string $error, bool $permanent, int $attempt): void
    {
        $status = $permanent ? 'failed_perm' : 'failed_temp';
        $backoff = $permanent ? 0 : min(3600, 60 * (2 ** max(0, $attempt - 1)));
        $next = $permanent ? 0 : time() + $backoff;
        Database::pdo()->prepare(
            "UPDATE base_social_outbox SET
                DELIVERY_STATUS=?, LOCKED_UNTIL=0, LOCKED_BY='', ATTEMPT=?, NEXT_ATTEMPT_AT=?,
                LAST_ERROR=?, DT_UPDATE=?
             WHERE ID=?"
        )->execute([
            $status,
            $attempt,
            $next,
            substr($error, 0, 512),
            time(),
            $id,
        ]);
        SocialJournal::log('outbox.failed', 'outbox', $id, ['permanent' => $permanent, 'error' => $error]);
    }

    public static function bumpAttempt(int $id): int
    {
        $row = self::find($id);
        $attempt = $row !== null ? ((int)$row['attempt'] + 1) : 1;
        Database::pdo()->prepare('UPDATE base_social_outbox SET ATTEMPT=?, DT_UPDATE=? WHERE ID=?')
            ->execute([$attempt, time(), $id]);

        return $attempt;
    }

    /** @param array<string,mixed> $ids */
    public static function saveExternalIds(int $id, array $ids, string $externalId = ''): void
    {
        Database::pdo()->prepare(
            'UPDATE base_social_outbox SET EXTERNAL_ID=IF(?=\'\', EXTERNAL_ID, ?), EXTERNAL_IDS_JSON=?, DT_UPDATE=? WHERE ID=?'
        )->execute([
            $externalId,
            $externalId,
            json_encode($ids, JSON_UNESCAPED_UNICODE),
            time(),
            $id,
        ]);
    }

    public static function retry(int $id): void
    {
        Database::pdo()->prepare(
            "UPDATE base_social_outbox SET
                DELIVERY_STATUS='pending', LOCKED_UNTIL=0, LOCKED_BY='', NEXT_ATTEMPT_AT=0, LAST_ERROR='', DT_UPDATE=?
             WHERE ID=?"
        )->execute([time(), $id]);
        SocialJournal::log('outbox.retry', 'outbox', $id, []);
    }

    public static function markManualSent(int $id, string $url = ''): void
    {
        Database::pdo()->prepare(
            "UPDATE base_social_outbox SET
                DELIVERY_STATUS='sent', LOCKED_UNTIL=0, LOCKED_BY='', LAST_ERROR='',
                EXTERNAL_URL=?, DT_UPDATE=?
             WHERE ID=?"
        )->execute([substr($url, 0, 512), time(), $id]);
        SocialJournal::log('outbox.manual_sent', 'outbox', $id, ['url' => $url]);
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        foreach ([
            'id', 'post_id', 'channel_id', 'publish_at', 'locked_until', 'attempt',
            'next_attempt_at', 'payload_revision', 'dt_create', 'dt_update',
        ] as $k) {
            $row[$k] = (int)($row[$k] ?? 0);
        }
        $extIds = [];
        if (!empty($row['external_ids_json'])) {
            $decoded = json_decode((string)$row['external_ids_json'], true);
            if (is_array($decoded)) {
                $extIds = $decoded;
            }
        }
        $row['external_ids'] = $extIds;
        $snapshot = null;
        if (!empty($row['payload_snapshot_json'])) {
            $decoded = json_decode((string)$row['payload_snapshot_json'], true);
            if (is_array($decoded)) {
                $snapshot = $decoded;
            }
        }
        $row['payload_snapshot'] = $snapshot;
        unset($row['external_ids_json'], $row['payload_snapshot_json']);

        return $row;
    }
}
