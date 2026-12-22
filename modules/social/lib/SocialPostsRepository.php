<?php
declare(strict_types=1);

final class SocialPostsRepository
{
    public const FORMATS = ['article', 'text', 'image', 'carousel', 'video', 'reel'];
    public const CONTENT_STATUSES = ['draft', 'in_review', 'approved', 'rejected', 'scheduled', 'cancelled'];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_posts')) {
            return null;
        }
        $st = Database::pdo()->prepare(self::selectSql() . ' WHERE p.ID = ?');
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $post = self::normalize($row);
        $post['hashtag_ids'] = self::hashtagIds($id);
        $post['media'] = self::mediaFor($id);

        return $post;
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $filters = [], int $limit = 100, int $offset = 0): array
    {
        if (!Database::tableExists('base_social_posts')) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $args = [];
        if (!empty($filters['material_id'])) {
            $where[] = 'p.MATERIAL_ID = ?';
            $args[] = (int)$filters['material_id'];
        }
        if (!empty($filters['channel_id'])) {
            $where[] = 'p.CHANNEL_ID = ?';
            $args[] = (int)$filters['channel_id'];
        }
        if (!empty($filters['locale'])) {
            $where[] = 'p.LOCALE = ?';
            $args[] = (string)$filters['locale'];
        }
        if (!empty($filters['content_status'])) {
            $where[] = 'p.CONTENT_STATUS = ?';
            $args[] = (string)$filters['content_status'];
        }
        if (!empty($filters['driver'])) {
            $where[] = 'c.DRIVER = ?';
            $args[] = (string)$filters['driver'];
        }
        if (!empty($filters['from_ts'])) {
            $where[] = 'p.PUBLISH_AT >= ?';
            $args[] = (int)$filters['from_ts'];
        }
        if (!empty($filters['to_ts'])) {
            $where[] = 'p.PUBLISH_AT <= ?';
            $args[] = (int)$filters['to_ts'];
        }
        if (!empty($filters['calendar'])) {
            $where[] = 'p.PUBLISH_AT > 0';
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_social_posts p
             LEFT JOIN base_social_channels c ON c.ID = p.CHANNEL_ID
             WHERE ' . $sqlWhere
        );
        $stc->execute($args);
        $total = (int)$stc->fetchColumn();
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $st = Database::pdo()->prepare(
            self::selectSql() . ' WHERE ' . $sqlWhere . ' ORDER BY p.PUBLISH_AT ASC, p.ID DESC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute($args);
        $items = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $items[] = self::normalize($row);
        }

        return ['items' => $items, 'total' => $total];
    }

    /** @return list<array<string,mixed>> */
    public static function forMaterial(int $materialId): array
    {
        return self::list(['material_id' => $materialId], 200, 0)['items'];
    }

    /** Public storefront article by channel + slug (mount mode). */
    public static function findStorefrontByChannelSlug(int $channelId, string $slug): ?array
    {
        $slug = trim($slug, '/');
        if ($channelId < 1 || $slug === '' || !Database::tableExists('base_social_posts')) {
            return null;
        }
        $now = time();
        $st = Database::pdo()->prepare(
            self::selectSql() . ' WHERE p.CHANNEL_ID = ? AND p.SLUG = ?
              AND p.CONTENT_STATUS IN (\'approved\',\'scheduled\')
              AND (p.PUBLISH_AT = 0 OR p.PUBLISH_AT <= ?)
             LIMIT 1'
        );
        $st->execute([$channelId, $slug, $now]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $post = self::normalize($row);
        $post['hashtag_ids'] = self::hashtagIds((int)$post['id']);
        $post['media'] = self::mediaFor((int)$post['id']);

        return $post;
    }

    /**
     * Approved/scheduled posts for a sites mount channel (newest first).
     *
     * @return list<array<string,mixed>>
     */
    /**
     * @param list<int> $excludeIds
     * @return list<array<string,mixed>>
     */
    public static function listStorefrontForChannel(
        int $channelId,
        int $limit = 100,
        int $offset = 0,
        array $excludeIds = []
    ): array {
        if ($channelId < 1 || !Database::tableExists('base_social_posts')) {
            return [];
        }
        $now = time();
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $exclude = [];
        foreach ($excludeIds as $xid) {
            $xid = (int)$xid;
            if ($xid > 0) {
                $exclude[$xid] = $xid;
            }
        }
        $excludeSql = $exclude !== []
            ? (' AND p.ID NOT IN (' . implode(',', array_map('intval', array_values($exclude))) . ')')
            : '';
        $st = Database::pdo()->prepare(
            self::selectSql() . ' WHERE p.CHANNEL_ID = ?
              AND p.CONTENT_STATUS IN (\'approved\',\'scheduled\')
              AND (p.PUBLISH_AT = 0 OR p.PUBLISH_AT <= ?)
              AND p.SLUG <> \'\'' . $excludeSql . '
             ORDER BY CASE WHEN p.PUBLISH_AT > 0 THEN p.PUBLISH_AT ELSE p.DT_CREATE END DESC, p.ID DESC
             LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute([$channelId, $now]);
        $items = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $post = self::normalize($row);
            $post['hashtag_ids'] = self::hashtagIds((int)$post['id']);
            $items[] = $post;
        }

        return $items;
    }

    /** @param list<int> $excludeIds */
    public static function countStorefrontForChannel(int $channelId, array $excludeIds = []): int
    {
        if ($channelId < 1 || !Database::tableExists('base_social_posts')) {
            return 0;
        }
        $now = time();
        $exclude = [];
        foreach ($excludeIds as $xid) {
            $xid = (int)$xid;
            if ($xid > 0) {
                $exclude[$xid] = $xid;
            }
        }
        $excludeSql = $exclude !== []
            ? (' AND p.ID NOT IN (' . implode(',', array_map('intval', array_values($exclude))) . ')')
            : '';
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_social_posts p
             WHERE p.CHANNEL_ID = ?
               AND p.CONTENT_STATUS IN (\'approved\',\'scheduled\')
               AND (p.PUBLISH_AT = 0 OR p.PUBLISH_AT <= ?)
               AND p.SLUG <> \'\'' . $excludeSql
        );
        $st->execute([$channelId, $now]);

        return (int)$st->fetchColumn();
    }

    /** Live storefront post by id (approved/scheduled, publish window). */
    public static function findStorefrontById(int $id, int $channelId = 0): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_posts')) {
            return null;
        }
        $now = time();
        $sql = self::selectSql() . ' WHERE p.ID = ?
              AND p.CONTENT_STATUS IN (\'approved\',\'scheduled\')
              AND (p.PUBLISH_AT = 0 OR p.PUBLISH_AT <= ?)
              AND p.SLUG <> \'\'';
        $args = [$id, $now];
        if ($channelId > 0) {
            $sql .= ' AND p.CHANNEL_ID = ?';
            $args[] = $channelId;
        }
        $sql .= ' LIMIT 1';
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $post = self::normalize($row);
        $post['hashtag_ids'] = self::hashtagIds((int)$post['id']);
        $post['media'] = self::mediaFor((int)$post['id']);

        return $post;
    }

    /**
     * Related live posts on the same channel by shared hashtags.
     *
     * @param list<int> $hashtagIds
     * @return list<array<string,mixed>>
     */
    public static function listRelatedStorefront(
        int $channelId,
        int $excludePostId,
        array $hashtagIds,
        int $limit = 4
    ): array {
        if ($channelId < 1 || $limit < 1 || !Database::tableExists('base_social_posts')) {
            return [];
        }
        $ids = [];
        foreach ($hashtagIds as $hid) {
            $hid = (int)$hid;
            if ($hid > 0) {
                $ids[$hid] = $hid;
            }
        }
        $limit = max(1, min(12, $limit));
        $now = time();
        if ($ids === []) {
            return self::listStorefrontForChannel($channelId, $limit, 0, $excludePostId > 0 ? [$excludePostId] : []);
        }
        $in = implode(',', array_map('intval', array_values($ids)));
        $st = Database::pdo()->prepare(
            self::selectSql() . ' INNER JOIN base_social_post_hashtags ph ON ph.POST_ID = p.ID
             WHERE p.CHANNEL_ID = ?
               AND ph.HASHTAG_ID IN (' . $in . ')
               AND p.ID <> ?
               AND p.CONTENT_STATUS IN (\'approved\',\'scheduled\')
               AND (p.PUBLISH_AT = 0 OR p.PUBLISH_AT <= ?)
               AND p.SLUG <> \'\'
             GROUP BY p.ID
             ORDER BY COUNT(*) DESC,
                      CASE WHEN p.PUBLISH_AT > 0 THEN p.PUBLISH_AT ELSE p.DT_CREATE END DESC,
                      p.ID DESC
             LIMIT ' . $limit
        );
        $st->execute([$channelId, $excludePostId, $now]);
        $items = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $post = self::normalize($row);
            $post['hashtag_ids'] = self::hashtagIds((int)$post['id']);
            $items[] = $post;
        }

        return $items;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listStorefrontForChannelTagged(int $channelId, int $hashtagId, int $limit = 100, int $offset = 0): array
    {
        if ($channelId < 1 || $hashtagId < 1 || !Database::tableExists('base_social_posts')) {
            return [];
        }
        $now = time();
        $limit = max(1, min(200, $limit));
        $offset = max(0, $offset);
        $st = Database::pdo()->prepare(
            self::selectSql() . ' INNER JOIN base_social_post_hashtags ph ON ph.POST_ID = p.ID
             WHERE p.CHANNEL_ID = ? AND ph.HASHTAG_ID = ?
              AND p.CONTENT_STATUS IN (\'approved\',\'scheduled\')
              AND (p.PUBLISH_AT = 0 OR p.PUBLISH_AT <= ?)
              AND p.SLUG <> \'\'
             ORDER BY CASE WHEN p.PUBLISH_AT > 0 THEN p.PUBLISH_AT ELSE p.DT_CREATE END DESC, p.ID DESC
             LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $st->execute([$channelId, $hashtagId, $now]);
        $items = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $post = self::normalize($row);
            $post['hashtag_ids'] = self::hashtagIds((int)$post['id']);
            $items[] = $post;
        }

        return $items;
    }

    public static function countStorefrontForChannelTagged(int $channelId, int $hashtagId): int
    {
        if ($channelId < 1 || $hashtagId < 1 || !Database::tableExists('base_social_posts')) {
            return 0;
        }
        $now = time();
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_social_posts p
             INNER JOIN base_social_post_hashtags ph ON ph.POST_ID = p.ID
             WHERE p.CHANNEL_ID = ? AND ph.HASHTAG_ID = ?
               AND p.CONTENT_STATUS IN (\'approved\',\'scheduled\')
               AND (p.PUBLISH_AT = 0 OR p.PUBLISH_AT <= ?)
               AND p.SLUG <> \'\''
        );
        $st->execute([$channelId, $hashtagId, $now]);

        return (int)$st->fetchColumn();
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $format = (string)($data['format'] ?? 'text');
        if (!in_array($format, self::FORMATS, true)) {
            $format = 'text';
        }
        $status = (string)($data['content_status'] ?? 'draft');
        if (!in_array($status, self::CONTENT_STATUSES, true)) {
            $status = 'draft';
        }
        $now = time();
        $authorName = substr(trim((string)($data['author_name'] ?? '')), 0, 255);
        if (self::hasAuthorNameColumn()) {
            Database::pdo()->prepare(
                'INSERT INTO base_social_posts
                    (MATERIAL_ID, CHANNEL_ID, LOCALE, FORMAT, TITLE, AUTHOR_NAME, BODY, HTML_BODY, SEO_TITLE, SEO_DESCRIPTION, SLUG,
                     CONTENT_STATUS, PUBLISH_AT, TIMEZONE, REVISION, APPROVED_AT, APPROVED_BY_TYPE, APPROVED_BY_ID,
                     CMS_PAGE_ID, UTM_SOURCE, UTM_MEDIUM, UTM_CAMPAIGN, DT_CREATE, DT_UPDATE)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,0,\'\',0,0,?,?,?,?,?)'
            )->execute([
                (int)($data['material_id'] ?? 0),
                (int)($data['channel_id'] ?? 0),
                substr(trim((string)($data['locale'] ?? '')), 0, 16),
                $format,
                substr(trim((string)($data['title'] ?? '')), 0, 255),
                $authorName,
                (string)($data['body'] ?? ''),
                (string)($data['html_body'] ?? ''),
                substr(trim((string)($data['seo_title'] ?? '')), 0, 255),
                (string)($data['seo_description'] ?? ''),
                substr(trim((string)($data['slug'] ?? '')), 0, 255),
                $status,
                (int)($data['publish_at'] ?? 0),
                substr(trim((string)($data['timezone'] ?? 'UTC')), 0, 64),
                substr(trim((string)($data['utm_source'] ?? '')), 0, 64),
                substr(trim((string)($data['utm_medium'] ?? '')), 0, 64),
                substr(trim((string)($data['utm_campaign'] ?? '')), 0, 128),
                $now,
                $now,
            ]);
        } else {
            Database::pdo()->prepare(
                'INSERT INTO base_social_posts
                    (MATERIAL_ID, CHANNEL_ID, LOCALE, FORMAT, TITLE, BODY, HTML_BODY, SEO_TITLE, SEO_DESCRIPTION, SLUG,
                     CONTENT_STATUS, PUBLISH_AT, TIMEZONE, REVISION, APPROVED_AT, APPROVED_BY_TYPE, APPROVED_BY_ID,
                     CMS_PAGE_ID, UTM_SOURCE, UTM_MEDIUM, UTM_CAMPAIGN, DT_CREATE, DT_UPDATE)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,0,\'\',0,0,?,?,?,?,?)'
            )->execute([
                (int)($data['material_id'] ?? 0),
                (int)($data['channel_id'] ?? 0),
                substr(trim((string)($data['locale'] ?? '')), 0, 16),
                $format,
                substr(trim((string)($data['title'] ?? '')), 0, 255),
                (string)($data['body'] ?? ''),
                (string)($data['html_body'] ?? ''),
                substr(trim((string)($data['seo_title'] ?? '')), 0, 255),
                (string)($data['seo_description'] ?? ''),
                substr(trim((string)($data['slug'] ?? '')), 0, 255),
                $status,
                (int)($data['publish_at'] ?? 0),
                substr(trim((string)($data['timezone'] ?? 'UTC')), 0, 64),
                substr(trim((string)($data['utm_source'] ?? '')), 0, 64),
                substr(trim((string)($data['utm_medium'] ?? '')), 0, 64),
                substr(trim((string)($data['utm_campaign'] ?? '')), 0, 128),
                $now,
                $now,
            ]);
        }
        $id = (int)Database::pdo()->lastInsertId();
        if (!empty($data['hashtag_ids']) && is_array($data['hashtag_ids'])) {
            self::setHashtags($id, $data['hashtag_ids']);
        }
        if (!empty($data['media']) && is_array($data['media'])) {
            self::setMedia($id, $data['media']);
        }
        SocialJournal::log('post.create', 'post', $id, ['format' => $format, 'status' => $status]);

        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('post not found');
        }
        $format = array_key_exists('format', $data) ? (string)$data['format'] : (string)$row['format'];
        if (!in_array($format, self::FORMATS, true)) {
            $format = (string)$row['format'];
        }
        $status = array_key_exists('content_status', $data) ? (string)$data['content_status'] : (string)$row['content_status'];
        if (!in_array($status, self::CONTENT_STATUSES, true)) {
            $status = (string)$row['content_status'];
        }

        $contentTouched = self::contentFieldsChanged($row, $data);
        $approvedAt = (int)$row['approved_at'];
        $approvedByType = (string)$row['approved_by_type'];
        $approvedById = (int)$row['approved_by_id'];
        $revision = (int)$row['revision'];

        if ($contentTouched) {
            $revision++;
            $channelId = array_key_exists('channel_id', $data) ? (int)$data['channel_id'] : (int)$row['channel_id'];
            if ($approvedAt > 0 && self::channelRequiresApproval($channelId)) {
                $approvedAt = 0;
                $approvedByType = '';
                $approvedById = 0;
                if (in_array($status, ['approved', 'scheduled'], true)) {
                    $status = 'draft';
                }
            }
        }

        $authorName = array_key_exists('author_name', $data)
            ? substr(trim((string)$data['author_name']), 0, 255)
            : (string)($row['author_name'] ?? '');
        if (self::hasAuthorNameColumn()) {
            Database::pdo()->prepare(
                'UPDATE base_social_posts SET
                    MATERIAL_ID=?, CHANNEL_ID=?, LOCALE=?, FORMAT=?, TITLE=?, AUTHOR_NAME=?, BODY=?, HTML_BODY=?,
                    SEO_TITLE=?, SEO_DESCRIPTION=?, SLUG=?, CONTENT_STATUS=?, PUBLISH_AT=?, TIMEZONE=?,
                    REVISION=?, APPROVED_AT=?, APPROVED_BY_TYPE=?, APPROVED_BY_ID=?,
                    CMS_PAGE_ID=?, UTM_SOURCE=?, UTM_MEDIUM=?, UTM_CAMPAIGN=?, DT_UPDATE=?
                 WHERE ID=?'
            )->execute([
                array_key_exists('material_id', $data) ? (int)$data['material_id'] : (int)$row['material_id'],
                array_key_exists('channel_id', $data) ? (int)$data['channel_id'] : (int)$row['channel_id'],
                substr(trim((string)($data['locale'] ?? $row['locale'])), 0, 16),
                $format,
                substr(trim((string)($data['title'] ?? $row['title'])), 0, 255),
                $authorName,
                (string)($data['body'] ?? $row['body']),
                (string)($data['html_body'] ?? $row['html_body']),
                substr(trim((string)($data['seo_title'] ?? $row['seo_title'])), 0, 255),
                (string)($data['seo_description'] ?? $row['seo_description']),
                substr(trim((string)($data['slug'] ?? $row['slug'])), 0, 255),
                $status,
                array_key_exists('publish_at', $data) ? (int)$data['publish_at'] : (int)$row['publish_at'],
                substr(trim((string)($data['timezone'] ?? $row['timezone'])), 0, 64),
                $revision,
                $approvedAt,
                $approvedByType,
                $approvedById,
                array_key_exists('cms_page_id', $data) ? (int)$data['cms_page_id'] : (int)$row['cms_page_id'],
                substr(trim((string)($data['utm_source'] ?? $row['utm_source'])), 0, 64),
                substr(trim((string)($data['utm_medium'] ?? $row['utm_medium'])), 0, 64),
                substr(trim((string)($data['utm_campaign'] ?? $row['utm_campaign'])), 0, 128),
                time(),
                $id,
            ]);
        } else {
            Database::pdo()->prepare(
                'UPDATE base_social_posts SET
                    MATERIAL_ID=?, CHANNEL_ID=?, LOCALE=?, FORMAT=?, TITLE=?, BODY=?, HTML_BODY=?,
                    SEO_TITLE=?, SEO_DESCRIPTION=?, SLUG=?, CONTENT_STATUS=?, PUBLISH_AT=?, TIMEZONE=?,
                    REVISION=?, APPROVED_AT=?, APPROVED_BY_TYPE=?, APPROVED_BY_ID=?,
                    CMS_PAGE_ID=?, UTM_SOURCE=?, UTM_MEDIUM=?, UTM_CAMPAIGN=?, DT_UPDATE=?
                 WHERE ID=?'
            )->execute([
                array_key_exists('material_id', $data) ? (int)$data['material_id'] : (int)$row['material_id'],
                array_key_exists('channel_id', $data) ? (int)$data['channel_id'] : (int)$row['channel_id'],
                substr(trim((string)($data['locale'] ?? $row['locale'])), 0, 16),
                $format,
                substr(trim((string)($data['title'] ?? $row['title'])), 0, 255),
                (string)($data['body'] ?? $row['body']),
                (string)($data['html_body'] ?? $row['html_body']),
                substr(trim((string)($data['seo_title'] ?? $row['seo_title'])), 0, 255),
                (string)($data['seo_description'] ?? $row['seo_description']),
                substr(trim((string)($data['slug'] ?? $row['slug'])), 0, 255),
                $status,
                array_key_exists('publish_at', $data) ? (int)$data['publish_at'] : (int)$row['publish_at'],
                substr(trim((string)($data['timezone'] ?? $row['timezone'])), 0, 64),
                $revision,
                $approvedAt,
                $approvedByType,
                $approvedById,
                array_key_exists('cms_page_id', $data) ? (int)$data['cms_page_id'] : (int)$row['cms_page_id'],
                substr(trim((string)($data['utm_source'] ?? $row['utm_source'])), 0, 64),
                substr(trim((string)($data['utm_medium'] ?? $row['utm_medium'])), 0, 64),
                substr(trim((string)($data['utm_campaign'] ?? $row['utm_campaign'])), 0, 128),
                time(),
                $id,
            ]);
        }
        if (array_key_exists('hashtag_ids', $data) && is_array($data['hashtag_ids'])) {
            self::setHashtags($id, $data['hashtag_ids']);
        }
        if (array_key_exists('media', $data) && is_array($data['media'])) {
            self::setMedia($id, $data['media']);
        }
        SocialJournal::log('post.update', 'post', $id, [
            'revision' => $revision,
            'status' => $status,
            'approval_reset' => $contentTouched && $approvedAt === 0 && (int)$row['approved_at'] > 0,
        ]);
    }

    public static function approve(int $id): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('post not found');
        }
        $actor = SocialJournal::resolveActor();
        Database::pdo()->prepare(
            'UPDATE base_social_posts SET CONTENT_STATUS=?, APPROVED_AT=?, APPROVED_BY_TYPE=?, APPROVED_BY_ID=?, DT_UPDATE=? WHERE ID=?'
        )->execute(['approved', time(), $actor['type'], $actor['id'], time(), $id]);
        SocialJournal::log('post.approve', 'post', $id, []);
    }

    public static function submitReview(int $id): void
    {
        Database::pdo()->prepare(
            'UPDATE base_social_posts SET CONTENT_STATUS=?, DT_UPDATE=? WHERE ID=?'
        )->execute(['in_review', time(), $id]);
        SocialJournal::log('post.submit_review', 'post', $id, []);
    }

    public static function delete(int $id): void
    {
        if ($id < 1) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_social_post_hashtags WHERE POST_ID = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM base_social_post_media WHERE POST_ID = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM base_social_posts WHERE ID = ?')->execute([$id]);
        SocialJournal::log('post.delete', 'post', $id, []);
    }

    /** @return list<int> */
    public static function hashtagIds(int $postId): array
    {
        $st = Database::pdo()->prepare('SELECT HASHTAG_ID FROM base_social_post_hashtags WHERE POST_ID = ?');
        $st->execute([$postId]);
        $ids = [];
        while ($hid = $st->fetchColumn()) {
            $ids[] = (int)$hid;
        }

        return $ids;
    }

    /** @param list<int|string> $ids */
    public static function setHashtags(int $postId, array $ids): void
    {
        Database::pdo()->prepare('DELETE FROM base_social_post_hashtags WHERE POST_ID = ?')->execute([$postId]);
        $ins = Database::pdo()->prepare('INSERT INTO base_social_post_hashtags (POST_ID, HASHTAG_ID) VALUES (?,?)');
        foreach ($ids as $hid) {
            $hid = (int)$hid;
            if ($hid > 0) {
                $ins->execute([$postId, $hid]);
            }
        }
    }

    /** @return list<array<string,mixed>> */
    public static function mediaFor(int $postId): array
    {
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, POST_ID AS post_id, ASSET_ID AS asset_id, MEDIA_ATTACHMENT_ID AS media_attachment_id,
                    CAPTION AS caption, ALT AS alt, SORT AS sort
             FROM base_social_post_media WHERE POST_ID = ? ORDER BY SORT ASC, ID ASC'
        );
        $st->execute([$postId]);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $row['id'] = (int)$row['id'];
            $row['post_id'] = (int)$row['post_id'];
            $row['asset_id'] = (int)$row['asset_id'];
            $row['media_attachment_id'] = (int)$row['media_attachment_id'];
            $row['sort'] = (int)$row['sort'];
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param list<array<string,mixed>> $items
     */
    public static function setMedia(int $postId, array $items): void
    {
        Database::pdo()->prepare('DELETE FROM base_social_post_media WHERE POST_ID = ?')->execute([$postId]);
        $ins = Database::pdo()->prepare(
            'INSERT INTO base_social_post_media (POST_ID, ASSET_ID, MEDIA_ATTACHMENT_ID, CAPTION, ALT, SORT)
             VALUES (?,?,?,?,?,?)'
        );
        $sort = 0;
        $firstAttachmentId = 0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $aid = (int)($item['media_attachment_id'] ?? 0);
            $ins->execute([
                $postId,
                (int)($item['asset_id'] ?? 0),
                $aid,
                (string)($item['caption'] ?? ''),
                substr((string)($item['alt'] ?? ''), 0, 512),
                array_key_exists('sort', $item) ? (int)$item['sort'] : $sort,
            ]);
            if ($firstAttachmentId < 1 && $aid > 0) {
                $firstAttachmentId = $aid;
            }
            $sort++;
        }
        // Prefer storefront cover: if an attachment is linked, ensure it is owned by the post as cover.
        if ($firstAttachmentId > 0
            && class_exists('MediaAttachmentsRepository', false)
            && Database::tableExists('base_media_attachments')
        ) {
            Database::pdo()->prepare(
                'UPDATE base_media_attachments
                 SET OWNER_TABLE = ?, OWNER_ID = ?, KIND = IF(KIND = \'\' OR KIND IS NULL OR KIND = \'image\', \'cover\', KIND)
                 WHERE ID = ? AND (OWNER_ID = 0 OR (OWNER_TABLE = ? AND OWNER_ID = ?) OR OWNER_TABLE = ?)'
            )->execute([
                'base_social_posts',
                $postId,
                $firstAttachmentId,
                'base_social_posts',
                $postId,
                '',
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function snapshot(int $postId): array
    {
        $post = self::find($postId);
        if ($post === null) {
            throw new InvalidArgumentException('post not found');
        }

        return self::snapshotFrom($post);
    }

    /**
     * What a publisher receives for a post row (saved or an unsaved preview candidate).
     *
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function snapshotFrom(array $post): array
    {
        $channel = null;
        if ((int)($post['channel_id'] ?? 0) > 0) {
            $channel = SocialChannelsRepository::publicDto(SocialChannelsRepository::find((int)$post['channel_id']));
        }
        $hashtags = [];
        foreach ((array)($post['hashtag_ids'] ?? []) as $hid) {
            $h = SocialHashtagsRepository::find((int)$hid);
            if ($h !== null) {
                $hashtags[] = $h;
            }
        }

        return [
            'post' => $post,
            'channel' => $channel,
            'hashtags' => $hashtags,
            'revision' => (int)($post['revision'] ?? 0),
            'snapshotted_at' => time(),
        ];
    }

    /**
     * Post row as it would be after `update($postId, $data)` — without writing anything.
     * `$postId` 0 = a post that does not exist yet. Used by previews (unsaved editor state).
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function previewCandidate(int $postId, array $data = []): array
    {
        $base = $postId > 0 ? self::find($postId) : null;
        if ($base === null) {
            $now = time();
            $base = [
                'id' => 0, 'material_id' => 0, 'channel_id' => 0, 'locale' => '', 'format' => 'text', 'title' => '',
                'author_name' => '', 'body' => '', 'html_body' => '', 'seo_title' => '', 'seo_description' => '',
                'slug' => '', 'content_status' => 'draft', 'publish_at' => 0, 'timezone' => 'UTC', 'revision' => 0,
                'approved_at' => 0, 'approved_by_type' => '', 'approved_by_id' => 0, 'cms_page_id' => 0,
                'utm_source' => '', 'utm_medium' => '', 'utm_campaign' => '', 'dt_create' => $now, 'dt_update' => $now,
                'hashtag_ids' => [], 'media' => [],
            ];
        }
        foreach (['locale', 'title', 'author_name', 'body', 'html_body', 'seo_title', 'seo_description', 'slug', 'timezone',
                     'utm_source', 'utm_medium', 'utm_campaign'] as $k) {
            if (isset($data[$k])) {
                $v = (string)$data[$k];
                $base[$k] = in_array($k, ['body', 'html_body', 'seo_description'], true) ? $v : trim($v);
            }
        }
        if (isset($data['format']) && in_array((string)$data['format'], self::FORMATS, true)) {
            $base['format'] = (string)$data['format'];
        }
        foreach (['channel_id', 'material_id', 'publish_at'] as $k) {
            if (array_key_exists($k, $data)) {
                $base[$k] = (int)$data[$k];
            }
        }
        if (array_key_exists('hashtag_ids', $data) && is_array($data['hashtag_ids'])) {
            $base['hashtag_ids'] = array_values(array_filter(array_map('intval', $data['hashtag_ids']), static fn (int $i): bool => $i > 0));
        }
        if (array_key_exists('media', $data) && is_array($data['media'])) {
            $media = [];
            $i = 0;
            foreach ($data['media'] as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $media[] = [
                    'id' => 0, 'post_id' => $postId,
                    'asset_id' => (int)($m['asset_id'] ?? 0),
                    'media_attachment_id' => (int)($m['media_attachment_id'] ?? 0),
                    'caption' => (string)($m['caption'] ?? ''),
                    'alt' => substr((string)($m['alt'] ?? ''), 0, 512),
                    'sort' => array_key_exists('sort', $m) ? (int)$m['sort'] : $i,
                ];
                $i++;
            }
            $base['media'] = $media;
        }

        return $base;
    }

    private static function selectSql(): string
    {
        $author = self::hasAuthorNameColumn() ? 'p.AUTHOR_NAME AS author_name,' : '\'\' AS author_name,';

        return 'SELECT p.ID AS id, p.MATERIAL_ID AS material_id, p.CHANNEL_ID AS channel_id, p.LOCALE AS locale,
                       p.FORMAT AS format, p.TITLE AS title, ' . $author . ' p.BODY AS body, p.HTML_BODY AS html_body,
                       p.SEO_TITLE AS seo_title, p.SEO_DESCRIPTION AS seo_description, p.SLUG AS slug,
                       p.CONTENT_STATUS AS content_status, p.PUBLISH_AT AS publish_at, p.TIMEZONE AS timezone,
                       p.REVISION AS revision, p.APPROVED_AT AS approved_at, p.APPROVED_BY_TYPE AS approved_by_type,
                       p.APPROVED_BY_ID AS approved_by_id, p.CMS_PAGE_ID AS cms_page_id,
                       p.UTM_SOURCE AS utm_source, p.UTM_MEDIUM AS utm_medium, p.UTM_CAMPAIGN AS utm_campaign,
                       p.DT_CREATE AS dt_create, p.DT_UPDATE AS dt_update,
                       c.DRIVER AS channel_driver, c.NAME AS channel_name
                FROM base_social_posts p
                LEFT JOIN base_social_channels c ON c.ID = p.CHANNEL_ID';
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        foreach ([
            'id', 'material_id', 'channel_id', 'publish_at', 'revision', 'approved_at', 'approved_by_id',
            'cms_page_id', 'dt_create', 'dt_update',
        ] as $k) {
            $row[$k] = (int)($row[$k] ?? 0);
        }
        $row['author_name'] = (string)($row['author_name'] ?? '');

        return $row;
    }

    private static function hasAuthorNameColumn(): bool
    {
        return Database::columnExists('base_social_posts', 'AUTHOR_NAME');
    }

    /** Fields that reach the channel (text, title, links via body/UTM, hashtags, images, target). */
    private const DELIVERY_SCALARS = [
        'locale', 'format', 'title', 'author_name', 'body', 'html_body', 'seo_title', 'seo_description',
        'slug', 'utm_source', 'utm_medium', 'utm_campaign',
    ];

    /**
     * Stable hash of everything a publisher sends (not dates, status, revision or approval).
     * Used to tell a real content change from a no-op editor re-save.
     *
     * @param array<string,mixed> $post post row shape (as returned by find / merged update payload)
     */
    public static function deliveryFingerprint(array $post): string
    {
        $out = ['channel_id' => (int)($post['channel_id'] ?? 0)];
        foreach (self::DELIVERY_SCALARS as $k) {
            $v = (string)($post[$k] ?? '');
            $out[$k] = in_array($k, ['body', 'html_body', 'seo_description'], true) ? $v : trim($v);
        }
        $tags = [];
        foreach ((array)($post['hashtag_ids'] ?? []) as $hid) {
            if ((int)$hid > 0) {
                $tags[(int)$hid] = true;
            }
        }
        $tags = array_keys($tags);
        sort($tags);
        $out['hashtag_ids'] = $tags;
        $media = [];
        $i = 0;
        foreach ((array)($post['media'] ?? []) as $m) {
            if (!is_array($m)) {
                continue;
            }
            $media[] = [
                (int)($m['asset_id'] ?? 0),
                (int)($m['media_attachment_id'] ?? 0),
                (string)($m['caption'] ?? ''),
                substr((string)($m['alt'] ?? ''), 0, 512),
                array_key_exists('sort', $m) ? (int)$m['sort'] : $i,
            ];
            $i++;
        }
        usort($media, static fn (array $a, array $b): int => $a[4] <=> $b[4]);
        $out['media'] = $media;

        return md5((string)json_encode($out, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Fingerprint the post would have after `update($row['id'], $data)` — lets callers refuse before writing.
     *
     * @param array<string,mixed> $row @param array<string,mixed> $data
     */
    public static function deliveryFingerprintAfter(array $row, array $data): string
    {
        $merged = $row;
        foreach (self::DELIVERY_SCALARS as $k) {
            if (isset($data[$k])) {
                $merged[$k] = $data[$k];
            }
        }
        if (array_key_exists('channel_id', $data)) {
            $merged['channel_id'] = (int)$data['channel_id'];
        }
        if (array_key_exists('hashtag_ids', $data) && is_array($data['hashtag_ids'])) {
            $merged['hashtag_ids'] = $data['hashtag_ids'];
        }
        if (array_key_exists('media', $data) && is_array($data['media'])) {
            $merged['media'] = $data['media'];
        }

        return self::deliveryFingerprint($merged);
    }

    /** @param array<string,mixed> $row @param array<string,mixed> $data */
    private static function contentFieldsChanged(array $row, array $data): bool
    {
        $keys = ['title', 'author_name', 'body', 'html_body', 'seo_title', 'seo_description', 'slug', 'format', 'locale', 'media', 'hashtag_ids'];
        foreach ($keys as $k) {
            if (array_key_exists($k, $data)) {
                return true;
            }
        }

        return false;
    }

    private static function channelRequiresApproval(int $channelId): bool
    {
        if ($channelId < 1) {
            return true;
        }
        $ch = SocialChannelsRepository::find($channelId);
        if ($ch === null) {
            return true;
        }
        $mode = (string)$ch['approval_mode'];

        return $mode === 'manual_place' || $mode === 'auto_after_approve';
    }
}
