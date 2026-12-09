<?php
declare(strict_types=1);

final class SocialMaterialsRepository
{
    /** Workflow readiness (kanban / content pipeline). */
    public const STATUSES = ['idea', 'research', 'draft', 'ready', 'archived'];

    /** Independent editorial moderation — not the same as STATUS. */
    public const EDITORIAL_STATUSES = [
        'unreviewed',
        'accepted',
        'supporting',
        'duplicate',
        'rejected',
        'needs_research',
    ];

    public const MATERIAL_KINDS = [
        '',
        'source',
        'article_idea',
        'case_study',
        'howto',
        'comparison',
        'ops_note',
        'other',
    ];

    public const FACT_STATUSES = [
        '',
        'unverified',
        'verified',
        'disputed',
        'outdated',
    ];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_materials')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectColumns() . '
             FROM base_social_materials m WHERE m.ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $items = [self::normalize($row)];
        self::attachTagsAndUsage($items);

        return $items[0];
    }

    /**
     * @param list<int> $ids
     * @param list<string>|null $fields null = full normalize; else compact/whitelist keys
     * @return list<array<string,mixed>>
     */
    public static function findMany(array $ids, ?array $fields = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !Database::tableExists('base_social_materials')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            'SELECT ' . self::selectColumns() . '
             FROM base_social_materials m WHERE m.ID IN (' . $ph . ')
             ORDER BY FIELD(m.ID,' . $ph . ')'
        );
        $st->execute(array_merge($ids, $ids));
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $out[] = self::normalize($row);
        }
        self::attachTagsAndUsage($out);
        if ($fields === null) {
            return $out;
        }

        return array_map(static fn (array $norm): array => self::project($norm, $fields), $out);
    }

    /** @return array<string,string> sort key => SQL expression (ListQuery allow-list) */
    public static function listSortMap(): array
    {
        $map = [
            'id' => 'm.ID',
            'title' => 'm.TITLE',
            'status' => 'm.STATUS',
            'author' => self::authorNameExpr('m'),
            'created' => 'm.DT_CREATE',
            'updated' => 'm.DT_UPDATE',
            'posts' => 'posts_count',
        ];
        if (self::hasColumn('EDITORIAL_STATUS')) {
            $map['editorial_status'] = 'm.EDITORIAL_STATUS';
        }
        if (self::hasColumn('PRIORITY')) {
            $map['priority'] = 'm.PRIORITY';
        }

        return $map;
    }

    /**
     * @param array<string,mixed> $filters
     * @return array{items:list<array<string,mixed>>,total:int,page:int,per_page:int,has_more:bool}
     */
    public static function list(array $filters = [], int $limit = 50, int $offset = 0): array
    {
        $empty = ['items' => [], 'total' => 0, 'page' => 1, 'per_page' => $limit, 'has_more' => false];
        if (!Database::tableExists('base_social_materials')) {
            return $empty;
        }
        $where = ['1=1'];
        $args = [];
        $status = trim((string)($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, self::STATUSES, true)) {
            $where[] = 'm.STATUS = ?';
            $args[] = $status;
        }
        if (!empty($filters['backlog'])) {
            $where[] = "m.STATUS IN ('idea','research')";
        }
        $editorial = trim((string)($filters['editorial_status'] ?? ''));
        if ($editorial !== '' && self::hasColumn('EDITORIAL_STATUS')
            && in_array($editorial, self::EDITORIAL_STATUSES, true)
        ) {
            $where[] = 'm.EDITORIAL_STATUS = ?';
            $args[] = $editorial;
        }
        $kind = trim((string)($filters['material_kind'] ?? ''));
        if ($kind !== '' && self::hasColumn('MATERIAL_KIND')) {
            $where[] = 'm.MATERIAL_KIND = ?';
            $args[] = substr($kind, 0, 64);
        }
        $used = strtolower(trim((string)($filters['used'] ?? '')));
        $usedDirect = 'EXISTS (SELECT 1 FROM base_social_posts p WHERE p.MATERIAL_ID = m.ID)';
        $usedIndirect = Database::tableExists('base_social_material_relations')
            ? "EXISTS (
                SELECT 1 FROM base_social_material_relations r
                INNER JOIN base_social_posts p2 ON p2.MATERIAL_ID = r.TARGET_MATERIAL_ID
                WHERE r.SOURCE_MATERIAL_ID = m.ID AND r.RELATION_TYPE = 'part_of'
              )"
            : '0';
        if ($used === '1' || $used === 'yes' || $used === 'true') {
            $where[] = '(' . $usedDirect . ' OR ' . $usedIndirect . ')';
        } elseif ($used === '0' || $used === 'no' || $used === 'false') {
            $where[] = 'NOT (' . $usedDirect . ' OR ' . $usedIndirect . ')';
        }
        $seriesId = (int)($filters['series_id'] ?? 0);
        if ($seriesId > 0 && Database::tableExists('base_social_series_materials')) {
            $where[] = 'EXISTS (SELECT 1 FROM base_social_series_materials sm WHERE sm.MATERIAL_ID = m.ID AND sm.SERIES_ID = ?)';
            $args[] = $seriesId;
        }
        self::appendTagFilters($where, $args, $filters);
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $likeParts = [
                'm.TITLE LIKE ?',
                'm.DESCRIPTION LIKE ?',
                'm.SOURCE_TEXT LIKE ?',
                'm.EDITORIAL_NOTES LIKE ?',
                self::authorNameExpr('m') . ' LIKE ?',
            ];
            $like = '%' . $q . '%';
            $likeArgs = [$like, $like, $like, $like, $like];
            if (self::hasColumn('SUMMARY')) {
                $likeParts[] = 'm.SUMMARY LIKE ?';
                $likeArgs[] = $like;
            }
            if (self::hasColumn('EDITORIAL_REASON')) {
                $likeParts[] = 'm.EDITORIAL_REASON LIKE ?';
                $likeArgs[] = $like;
            }
            $where[] = '(' . implode(' OR ', $likeParts) . ')';
            array_push($args, ...$likeArgs);
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = Database::pdo()->prepare('SELECT COUNT(*) FROM base_social_materials m WHERE ' . $sqlWhere);
        $stc->execute($args);
        $total = (int)$stc->fetchColumn();

        $page = max(1, (int)($filters['page'] ?? 0));
        if (array_key_exists('limit', $filters)) {
            $limit = (int)$filters['limit'];
        }
        if (array_key_exists('per_page', $filters)) {
            $limit = (int)$filters['per_page'];
        }
        if (array_key_exists('offset', $filters)) {
            $offset = (int)$filters['offset'];
        } elseif ($page > 0 && $limit > 0) {
            $offset = ($page - 1) * $limit;
        }
        $offset = max(0, $offset);
        if ($limit !== 0) {
            $limit = max(1, min(200, $limit));
        }
        if ($page < 1) {
            $page = $limit > 0 ? (int)floor($offset / $limit) + 1 : 1;
        }

        $order = trim((string)($filters['order'] ?? ''));
        if ($order === '') {
            $order = 'm.DT_UPDATE DESC, m.ID DESC';
            $sort = strtolower(trim((string)($filters['sort'] ?? '')));
            if ($sort === 'created') {
                $order = 'm.DT_CREATE DESC, m.ID DESC';
            } elseif ($sort === 'used') {
                $order = 'posts_count DESC, m.DT_UPDATE DESC, m.ID DESC';
            } elseif ($sort === 'unused') {
                $order = 'posts_count ASC, m.DT_UPDATE DESC, m.ID DESC';
            } elseif ($sort === 'priority' && self::hasColumn('PRIORITY')) {
                $order = 'm.PRIORITY DESC, m.DT_UPDATE DESC, m.ID DESC';
            } elseif ($sort === 'editorial_status' && self::hasColumn('EDITORIAL_STATUS')) {
                $order = 'm.EDITORIAL_STATUS ASC, m.DT_UPDATE DESC, m.ID DESC';
            }
        }
        $order = self::stabilizeOrder($order);

        $sql = 'SELECT ' . self::selectColumns() . '
             FROM base_social_materials m WHERE ' . $sqlWhere . ' ORDER BY ' . $order;
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        $items = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $items[] = self::normalize($row);
        }
        self::attachTagsAndUsage($items);
        $hasMore = $limit > 0 && ($offset + count($items)) < $total;

        return [
            'items' => $items,
            'total' => $total,
            'page' => $page,
            'per_page' => $limit > 0 ? $limit : $total,
            'has_more' => $hasMore,
        ];
    }

    /**
     * Compact row for MCP lists (avoids tool-payload truncation).
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function compactRow(array $row): array
    {
        $tags = $row['tags'] ?? [];
        if (!is_array($tags)) {
            $tags = [];
        }
        // Compact: prefer name list; keep objects if already structured.
        $tagOut = [];
        foreach ($tags as $t) {
            if (is_array($t)) {
                $tagOut[] = [
                    'id' => (int)($t['id'] ?? 0),
                    'name' => (string)($t['name'] ?? ''),
                    'slug' => (string)($t['slug'] ?? ''),
                    'tag_type' => (string)($t['tag_type'] ?? 'other'),
                ];
            } elseif (is_string($t) && $t !== '') {
                $tagOut[] = $t;
            }
        }

        return [
            'id' => (int)($row['id'] ?? 0),
            'title' => (string)($row['title'] ?? ''),
            'summary' => (string)($row['summary'] ?? ''),
            'tags' => $tagOut,
            'material_kind' => (string)($row['material_kind'] ?? ''),
            'editorial_status' => (string)($row['editorial_status'] ?? 'unreviewed'),
            'editorial_score' => (int)($row['editorial_score'] ?? 0),
            'fact_status' => (string)($row['fact_status'] ?? ''),
            'status' => (string)($row['status'] ?? ''),
            'priority' => (int)($row['priority'] ?? 0),
            'author_name' => (string)($row['author_name'] ?? ''),
            'posts_count' => (int)($row['posts_count'] ?? 0),
            'used' => !empty($row['used']),
            'used_indirect' => !empty($row['used_indirect']),
            'dt_create' => (int)($row['dt_create'] ?? 0),
            'dt_update' => (int)($row['dt_update'] ?? 0),
            'experience_at' => (int)($row['experience_at'] ?? 0),
            'last_verified_at' => (int)($row['last_verified_at'] ?? 0),
        ];
    }

    /** @return array<string,mixed> */
    public static function backlogSummary(array $filters = []): array
    {
        if (!Database::tableExists('base_social_materials')) {
            return ['ok' => true, 'total' => 0];
        }
        $total = (int)Database::pdo()->query('SELECT COUNT(*) FROM base_social_materials')->fetchColumn();
        $byStatus = [];
        $st = Database::pdo()->query('SELECT STATUS AS k, COUNT(*) AS c FROM base_social_materials GROUP BY STATUS');
        while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
            $byStatus[(string)$row['k']] = (int)$row['c'];
        }
        $byEditorial = [];
        if (self::hasColumn('EDITORIAL_STATUS')) {
            $st = Database::pdo()->query(
                'SELECT EDITORIAL_STATUS AS k, COUNT(*) AS c FROM base_social_materials GROUP BY EDITORIAL_STATUS'
            );
            while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
                $byEditorial[(string)$row['k']] = (int)$row['c'];
            }
        }
        $byPriority = [];
        if (self::hasColumn('PRIORITY')) {
            $st = Database::pdo()->query(
                'SELECT PRIORITY AS k, COUNT(*) AS c FROM base_social_materials GROUP BY PRIORITY ORDER BY PRIORITY DESC'
            );
            while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
                $byPriority[(string)(int)$row['k']] = (int)$row['c'];
            }
        }
        $used = 0;
        $unused = 0;
        if (Database::tableExists('base_social_posts')) {
            $used = (int)Database::pdo()->query(
                'SELECT COUNT(DISTINCT m.ID) FROM base_social_materials m
                 INNER JOIN base_social_posts p ON p.MATERIAL_ID = m.ID'
            )->fetchColumn();
            $unused = max(0, $total - $used);
        }
        $tagCounts = [];
        if (Database::tableExists('base_social_material_tags') && Database::tableExists('base_social_material_tag_links')) {
            $st = Database::pdo()->query(
                'SELECT t.NAME AS name, COUNT(*) AS c
                 FROM base_social_material_tag_links l
                 INNER JOIN base_social_material_tags t ON t.ID = l.TAG_ID
                 GROUP BY t.ID, t.NAME
                 ORDER BY c DESC, t.NAME ASC
                 LIMIT 40'
            );
            while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
                $tagCounts[(string)$row['name']] = (int)$row['c'];
            }
        } elseif (self::hasColumn('TAGS_JSON')) {
            $st = Database::pdo()->query('SELECT TAGS_JSON FROM base_social_materials WHERE TAGS_JSON IS NOT NULL AND TAGS_JSON <> \'\'');
            while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
                $tags = self::decodeTags($row['TAGS_JSON'] ?? null);
                foreach ($tags as $t) {
                    $tagCounts[$t] = ($tagCounts[$t] ?? 0) + 1;
                }
            }
            arsort($tagCounts);
            $tagCounts = array_slice($tagCounts, 0, 40, true);
        }
        $series = [];
        if (Database::tableExists('base_social_series') && Database::tableExists('base_social_series_materials')) {
            $st = Database::pdo()->query(
                'SELECT s.ID AS id, s.TITLE AS title, COUNT(sm.MATERIAL_ID) AS materials_count
                 FROM base_social_series s
                 LEFT JOIN base_social_series_materials sm ON sm.SERIES_ID = s.ID
                 GROUP BY s.ID, s.TITLE
                 ORDER BY s.NUM ASC, s.ID ASC'
            );
            while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
                $series[] = [
                    'id' => (int)$row['id'],
                    'title' => (string)$row['title'],
                    'materials_count' => (int)$row['materials_count'],
                ];
            }
        }

        return [
            'ok' => true,
            'total' => $total,
            'by_status' => $byStatus,
            'by_editorial_status' => $byEditorial,
            'by_priority' => $byPriority,
            'used' => $used,
            'unused' => $unused,
            'tags' => $tagCounts,
            'series' => $series,
        ];
    }

    /** @param list<int> $ids */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || !Database::tableExists('base_social_materials')) {
            return 0;
        }
        $done = 0;
        foreach ($ids as $id) {
            self::delete($id);
            $done++;
        }

        return $done;
    }

    /** @param list<int> $ids */
    public static function setStatusByIds(array $ids, string $status): int
    {
        if (!in_array($status, self::STATUSES, true) || !Database::tableExists('base_social_materials')) {
            return 0;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            'UPDATE base_social_materials SET STATUS = ?, DT_UPDATE = ? WHERE ID IN (' . $ph . ')'
        );
        $st->execute(array_merge([$status, time()], $ids));
        foreach ($ids as $id) {
            SocialJournal::log('material.status', 'material', $id, ['status' => $status]);
        }

        return $st->rowCount();
    }

    /**
     * @param list<int> $ids
     */
    public static function setEditorialByIds(array $ids, string $editorialStatus, string $reason = ''): int
    {
        if (!self::hasColumn('EDITORIAL_STATUS')
            || !in_array($editorialStatus, self::EDITORIAL_STATUSES, true)
        ) {
            return 0;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $reason = substr(trim($reason), 0, 2000);
        if (self::hasColumn('EDITORIAL_REASON')) {
            $st = Database::pdo()->prepare(
                'UPDATE base_social_materials SET EDITORIAL_STATUS = ?, EDITORIAL_REASON = ?, DT_UPDATE = ?
                 WHERE ID IN (' . $ph . ')'
            );
            $st->execute(array_merge([$editorialStatus, $reason !== '' ? $reason : null, time()], $ids));
        } else {
            $st = Database::pdo()->prepare(
                'UPDATE base_social_materials SET EDITORIAL_STATUS = ?, DT_UPDATE = ?
                 WHERE ID IN (' . $ph . ')'
            );
            $st->execute(array_merge([$editorialStatus, time()], $ids));
        }
        foreach ($ids as $id) {
            SocialJournal::log('material.editorial', 'material', $id, [
                'editorial_status' => $editorialStatus,
                'editorial_reason' => $reason,
            ]);
        }

        return $st->rowCount();
    }

    public static function postsCount(int $id): int
    {
        if ($id < 1 || !Database::tableExists('base_social_posts')) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_social_posts WHERE MATERIAL_ID = ?');
        $st->execute([$id]);

        return (int)$st->fetchColumn();
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $actor = SocialJournal::resolveActor();
        $now = time();
        $status = (string)($data['status'] ?? 'idea');
        if (!in_array($status, self::STATUSES, true)) {
            $status = 'idea';
        }
        $editorial = (string)($data['editorial_status'] ?? 'unreviewed');
        if (!in_array($editorial, self::EDITORIAL_STATUSES, true)) {
            $editorial = 'unreviewed';
        }
        $cols = ['TITLE', 'DESCRIPTION', 'SOURCE_TEXT', 'SOURCES_JSON', 'EDITORIAL_NOTES', 'STATUS', 'AUTHOR_TYPE', 'AUTHOR_ID'];
        $params = [
            substr(trim((string)($data['title'] ?? '')), 0, 255),
            (string)($data['description'] ?? ''),
            (string)($data['source_text'] ?? ''),
            self::encodeSources($data['sources'] ?? ($data['sources_json'] ?? null)),
            (string)($data['editorial_notes'] ?? ''),
            $status,
            (string)($data['author_type'] ?? $actor['type']),
            (int)($data['author_id'] ?? $actor['id']),
        ];
        if (self::hasAuthorNameColumn()) {
            $cols[] = 'AUTHOR_NAME';
            $params[] = substr(trim((string)($data['author_name'] ?? '')), 0, 255);
        }
        self::appendOptionalWriteCols($cols, $params, $data, $editorial);
        $cols[] = 'DT_CREATE';
        $cols[] = 'DT_UPDATE';
        $params[] = $now;
        $params[] = $now;
        $ph = implode(',', array_fill(0, count($cols), '?'));
        Database::pdo()->prepare(
            'INSERT INTO base_social_materials (' . implode(', ', $cols) . ') VALUES (' . $ph . ')'
        )->execute($params);
        $id = (int)Database::pdo()->lastInsertId();
        if (array_key_exists('tags', $data) || array_key_exists('tag_ids', $data)) {
            self::applyTagsInput($id, $data, 'replace');
        }
        SocialJournal::log('material.create', 'material', $id, [
            'status' => $status,
            'editorial_status' => $editorial,
        ]);

        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('material not found');
        }
        if (array_key_exists('editorial_priority', $data) && !array_key_exists('priority', $data)) {
            $data['priority'] = $data['editorial_priority'];
        }
        $merged = array_merge($row, $data);
        $status = (string)($merged['status'] ?? 'idea');
        if (!in_array($status, self::STATUSES, true)) {
            $status = (string)$row['status'];
        }
        $editorial = (string)($merged['editorial_status'] ?? 'unreviewed');
        if (!in_array($editorial, self::EDITORIAL_STATUSES, true)) {
            $editorial = (string)($row['editorial_status'] ?? 'unreviewed');
        }
        $sets = [
            'TITLE=?', 'DESCRIPTION=?', 'SOURCE_TEXT=?', 'SOURCES_JSON=?', 'EDITORIAL_NOTES=?', 'STATUS=?',
            'AUTHOR_TYPE=?', 'AUTHOR_ID=?',
        ];
        $params = [
            substr(trim((string)($merged['title'] ?? '')), 0, 255),
            (string)($merged['description'] ?? ''),
            (string)($merged['source_text'] ?? ''),
            self::encodeSources($merged['sources'] ?? ($merged['sources_json'] ?? null)),
            (string)($merged['editorial_notes'] ?? ''),
            $status,
            substr(trim((string)($merged['author_type'] ?? 'user')), 0, 32),
            (int)($merged['author_id'] ?? 0),
        ];
        if (self::hasAuthorNameColumn()) {
            $sets[] = 'AUTHOR_NAME=?';
            $params[] = substr(trim((string)($merged['author_name'] ?? '')), 0, 255);
        }
        $optCols = [];
        $optParams = [];
        self::appendOptionalWriteCols($optCols, $optParams, $merged, $editorial);
        foreach ($optCols as $i => $col) {
            $sets[] = $col . '=?';
            $params[] = $optParams[$i];
        }
        $sets[] = 'DT_UPDATE=?';
        $params[] = time();
        $params[] = $id;
        Database::pdo()->prepare(
            'UPDATE base_social_materials SET ' . implode(', ', $sets) . ' WHERE ID=?'
        )->execute($params);
        if (array_key_exists('tags', $data) || array_key_exists('tag_ids', $data) || array_key_exists('tags_mode', $data)) {
            $mode = (string)($data['tags_mode'] ?? 'replace');
            self::applyTagsInput($id, $data, $mode);
        }
        SocialJournal::log('material.update', 'material', $id, [
            'status' => $status,
            'editorial_status' => $editorial,
        ]);
    }

    /**
     * Per-item bulk editorial update. One failure does not stop the rest.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array{id:int,success:bool,error:?string,material?:array<string,mixed>}>
     */
    public static function bulkUpdate(array $items): array
    {
        $out = [];
        $n = 0;
        foreach ($items as $item) {
            if ($n >= 50) {
                $out[] = [
                    'id' => is_array($item) ? (int)($item['id'] ?? 0) : 0,
                    'success' => false,
                    'error' => 'batch limit 50 exceeded',
                ];
                continue;
            }
            $n++;
            if (!is_array($item)) {
                $out[] = ['id' => 0, 'success' => false, 'error' => 'invalid item'];
                continue;
            }
            $id = (int)($item['id'] ?? 0);
            if ($id < 1) {
                $out[] = ['id' => 0, 'success' => false, 'error' => 'id required'];
                continue;
            }
            try {
                if (self::find($id) === null) {
                    $out[] = ['id' => $id, 'success' => false, 'error' => 'not found'];
                    continue;
                }
                $patch = self::normalizeBulkPatch($item);
                if ($patch === []) {
                    $out[] = ['id' => $id, 'success' => false, 'error' => 'no supported fields'];
                    continue;
                }
                self::update($id, $patch);
                $out[] = [
                    'id' => $id,
                    'success' => true,
                    'error' => null,
                    'material' => self::find($id),
                ];
            } catch (Throwable $e) {
                $out[] = ['id' => $id, 'success' => false, 'error' => $e->getMessage()];
            }
        }

        return $out;
    }

    public static function delete(int $id): void
    {
        if ($id < 1) {
            return;
        }
        if (Database::tableExists('base_social_series_materials')) {
            Database::pdo()->prepare('DELETE FROM base_social_series_materials WHERE MATERIAL_ID = ?')->execute([$id]);
        }
        if (Database::tableExists('base_social_material_tag_links')) {
            Database::pdo()->prepare('DELETE FROM base_social_material_tag_links WHERE MATERIAL_ID = ?')->execute([$id]);
        }
        if (Database::tableExists('base_social_material_relations')) {
            Database::pdo()->prepare(
                'DELETE FROM base_social_material_relations WHERE SOURCE_MATERIAL_ID = ? OR TARGET_MATERIAL_ID = ?'
            )->execute([$id, $id]);
        }
        Database::pdo()->prepare('DELETE FROM base_social_materials WHERE ID = ?')->execute([$id]);
        SocialJournal::log('material.delete', 'material', $id, []);
    }

    private static function selectColumns(): string
    {
        $cols = [
            'm.ID AS id',
            'm.TITLE AS title',
            'm.DESCRIPTION AS description',
            'm.SOURCE_TEXT AS source_text',
            'm.SOURCES_JSON AS sources_json',
            'm.EDITORIAL_NOTES AS editorial_notes',
            'm.STATUS AS status',
            'm.AUTHOR_TYPE AS author_type',
            'm.AUTHOR_ID AS author_id',
            self::authorNameSelect('m'),
            'm.DT_CREATE AS dt_create',
            'm.DT_UPDATE AS dt_update',
            '(SELECT COUNT(*) FROM base_social_posts p WHERE p.MATERIAL_ID = m.ID) AS posts_count',
        ];
        $optional = [
            'SUMMARY' => 'm.SUMMARY AS summary',
            'EDITORIAL_STATUS' => 'm.EDITORIAL_STATUS AS editorial_status',
            'EDITORIAL_REASON' => 'm.EDITORIAL_REASON AS editorial_reason',
            'PRIORITY' => 'm.PRIORITY AS priority',
            'EDITORIAL_SCORE' => 'm.EDITORIAL_SCORE AS editorial_score',
            'FACT_STATUS' => 'm.FACT_STATUS AS fact_status',
            'EXPERIENCE_AT' => 'm.EXPERIENCE_AT AS experience_at',
            'LAST_VERIFIED_AT' => 'm.LAST_VERIFIED_AT AS last_verified_at',
            'MATERIAL_KIND' => 'm.MATERIAL_KIND AS material_kind',
            'TAGS_JSON' => 'm.TAGS_JSON AS tags_json',
            'SOURCE_AGENT' => 'm.SOURCE_AGENT AS source_agent',
            'SOURCE_SESSION_REF' => 'm.SOURCE_SESSION_REF AS source_session_ref',
            'SOURCE_REPOSITORY' => 'm.SOURCE_REPOSITORY AS source_repository',
            'SOURCE_COMMIT' => 'm.SOURCE_COMMIT AS source_commit',
            'SOURCE_MODULE' => 'm.SOURCE_MODULE AS source_module',
        ];
        foreach ($optional as $col => $expr) {
            if (self::hasColumn($col)) {
                $cols[] = $expr;
            }
        }

        return implode(",\n                    ", $cols);
    }

    /**
     * @param list<string> $cols
     * @param list<mixed> $params
     * @param array<string,mixed> $data
     */
    private static function appendOptionalWriteCols(array &$cols, array &$params, array $data, string $editorial): void
    {
        if (self::hasColumn('SUMMARY')) {
            $cols[] = 'SUMMARY';
            $params[] = self::clipSummary((string)($data['summary'] ?? ''));
        }
        if (self::hasColumn('EDITORIAL_STATUS')) {
            $cols[] = 'EDITORIAL_STATUS';
            $params[] = $editorial;
        }
        if (self::hasColumn('EDITORIAL_REASON')) {
            $cols[] = 'EDITORIAL_REASON';
            $reason = trim((string)($data['editorial_reason'] ?? ''));
            $params[] = $reason !== '' ? substr($reason, 0, 2000) : null;
        }
        if (self::hasColumn('PRIORITY')) {
            $cols[] = 'PRIORITY';
            $prio = $data['priority'] ?? $data['editorial_priority'] ?? 0;
            $params[] = max(-100, min(100, (int)$prio));
        }
        if (self::hasColumn('EDITORIAL_SCORE')) {
            $cols[] = 'EDITORIAL_SCORE';
            $params[] = max(-100, min(100, (int)($data['editorial_score'] ?? 0)));
        }
        if (self::hasColumn('FACT_STATUS')) {
            $cols[] = 'FACT_STATUS';
            $fs = trim((string)($data['fact_status'] ?? ''));
            if ($fs !== '' && !in_array($fs, self::FACT_STATUSES, true)) {
                $fs = '';
            }
            $params[] = $fs;
        }
        if (self::hasColumn('EXPERIENCE_AT')) {
            $cols[] = 'EXPERIENCE_AT';
            $params[] = self::parseTs($data['experience_at'] ?? 0);
        }
        if (self::hasColumn('LAST_VERIFIED_AT')) {
            $cols[] = 'LAST_VERIFIED_AT';
            $params[] = self::parseTs($data['last_verified_at'] ?? 0);
        }
        if (self::hasColumn('MATERIAL_KIND')) {
            $cols[] = 'MATERIAL_KIND';
            $kind = substr(trim((string)($data['material_kind'] ?? '')), 0, 64);
            if ($kind === '') {
                $kind = 'source';
            }
            $params[] = $kind;
        }
        // TAGS_JSON is synced from dictionary links when tags input is applied.
        if (self::hasColumn('TAGS_JSON') && !Database::tableExists('base_social_material_tag_links')
            && (array_key_exists('tags', $data) || array_key_exists('tags_json', $data))
        ) {
            $cols[] = 'TAGS_JSON';
            $params[] = self::encodeTags($data['tags'] ?? ($data['tags_json'] ?? null));
        }
        foreach ([
            'SOURCE_AGENT' => 'source_agent',
            'SOURCE_SESSION_REF' => 'source_session_ref',
            'SOURCE_REPOSITORY' => 'source_repository',
            'SOURCE_COMMIT' => 'source_commit',
            'SOURCE_MODULE' => 'source_module',
        ] as $col => $key) {
            if (!self::hasColumn($col)) {
                continue;
            }
            $cols[] = $col;
            $params[] = substr(trim((string)($data[$key] ?? '')), 0, $col === 'SOURCE_COMMIT' ? 64 : 255);
        }
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['author_id'] = (int)$row['author_id'];
        $row['dt_create'] = (int)$row['dt_create'];
        $row['dt_update'] = (int)$row['dt_update'];
        $row['posts_count'] = (int)($row['posts_count'] ?? 0);
        $row['used'] = $row['posts_count'] > 0;
        $row['used_indirect'] = false;
        $row['author_name'] = (string)($row['author_name'] ?? '');
        $row['summary'] = (string)($row['summary'] ?? '');
        $row['editorial_status'] = (string)($row['editorial_status'] ?? 'unreviewed');
        if ($row['editorial_status'] === '' || !in_array($row['editorial_status'], self::EDITORIAL_STATUSES, true)) {
            $row['editorial_status'] = 'unreviewed';
        }
        $row['editorial_reason'] = (string)($row['editorial_reason'] ?? '');
        $row['priority'] = (int)($row['priority'] ?? 0);
        $row['editorial_score'] = (int)($row['editorial_score'] ?? 0);
        $row['fact_status'] = (string)($row['fact_status'] ?? '');
        if ($row['fact_status'] !== '' && !in_array($row['fact_status'], self::FACT_STATUSES, true)) {
            $row['fact_status'] = '';
        }
        $row['experience_at'] = (int)($row['experience_at'] ?? 0);
        $row['last_verified_at'] = (int)($row['last_verified_at'] ?? 0);
        $row['material_kind'] = (string)($row['material_kind'] ?? '');
        if ($row['material_kind'] === '') {
            $row['material_kind'] = 'source';
        }
        $row['tags'] = self::decodeTags($row['tags_json'] ?? null);
        unset($row['tags_json']);
        foreach (['source_agent', 'source_session_ref', 'source_repository', 'source_commit', 'source_module'] as $k) {
            $row[$k] = (string)($row[$k] ?? '');
        }
        $sources = [];
        if (!empty($row['sources_json'])) {
            $decoded = json_decode((string)$row['sources_json'], true);
            if (is_array($decoded)) {
                $sources = $decoded;
            }
        }
        $row['sources'] = $sources;
        unset($row['sources_json']);

        return $row;
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string> $fields
     * @return array<string,mixed>
     */
    private static function project(array $row, array $fields): array
    {
        if ($fields === []) {
            return self::compactRow($row);
        }
        $out = [];
        foreach ($fields as $f) {
            $f = trim((string)$f);
            if ($f === '' || !array_key_exists($f, $row)) {
                continue;
            }
            $out[$f] = $row[$f];
        }
        if ($out === []) {
            return self::compactRow($row);
        }
        if (!isset($out['id'])) {
            $out['id'] = (int)$row['id'];
        }

        return $out;
    }

    private static function stabilizeOrder(string $order): string
    {
        if (preg_match('/\bm\.ID\b/i', $order)) {
            return $order;
        }
        if (preg_match('/\bASC\s*$/i', $order)) {
            return $order . ', m.ID ASC';
        }

        return $order . ', m.ID DESC';
    }

    private static function clipSummary(string $text): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return null;
        }
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, 500);
        }

        return substr($text, 0, 500);
    }

    private static function encodeTags(mixed $tags): ?string
    {
        $list = self::decodeTags($tags);
        if ($list === []) {
            return null;
        }

        return json_encode($list, JSON_UNESCAPED_UNICODE);
    }

    /** @return list<string> */
    private static function decodeTags(mixed $tags): array
    {
        if ($tags === null || $tags === '') {
            return [];
        }
        if (is_string($tags)) {
            $trim = trim($tags);
            $decoded = json_decode($trim, true);
            if (is_array($decoded)) {
                $tags = $decoded;
            } else {
                $tags = preg_split('/[,;\n]+/', $trim) ?: [];
            }
        }
        if (!is_array($tags)) {
            return [];
        }
        $out = [];
        foreach ($tags as $t) {
            $t = trim((string)$t);
            if ($t === '') {
                continue;
            }
            $t = function_exists('mb_substr') ? mb_substr($t, 0, 64) : substr($t, 0, 64);
            $out[$t] = $t;
        }

        return array_values($out);
    }

    private static function encodeSources(mixed $sources): ?string
    {
        if ($sources === null || $sources === '') {
            return null;
        }
        if (is_string($sources)) {
            $trim = trim($sources);
            if ($trim === '') {
                return null;
            }
            $decoded = json_decode($trim, true);
            if (is_array($decoded)) {
                return json_encode($decoded, JSON_UNESCAPED_UNICODE);
            }
            $lines = preg_split('/\R+/', $trim) ?: [];
            $list = [];
            foreach ($lines as $line) {
                $line = trim($line);
                if ($line !== '') {
                    $list[] = ['url' => $line];
                }
            }

            return $list === [] ? null : json_encode($list, JSON_UNESCAPED_UNICODE);
        }
        if (is_array($sources)) {
            return json_encode($sources, JSON_UNESCAPED_UNICODE);
        }

        return null;
    }

    private static function hasAuthorNameColumn(): bool
    {
        return self::hasColumn('AUTHOR_NAME');
    }

    private static function hasColumn(string $column): bool
    {
        return Database::columnExists('base_social_materials', $column);
    }

    private static function authorNameExpr(string $alias = 'm'): string
    {
        if (self::hasAuthorNameColumn()) {
            return $alias . '.AUTHOR_NAME';
        }

        return '\'\'';
    }

    private static function authorNameSelect(string $alias = 'm'): string
    {
        return self::authorNameExpr($alias) . ' AS author_name';
    }

    /**
     * @param list<string> $where
     * @param list<mixed> $args
     * @param array<string,mixed> $filters
     */
    private static function appendTagFilters(array &$where, array &$args, array $filters): void
    {
        $raw = $filters['tags'] ?? $filters['tag'] ?? null;
        $tagIds = $filters['tag_ids'] ?? null;
        $names = [];
        if (is_string($raw) && trim($raw) !== '') {
            $names = array_values(array_filter(array_map('trim', preg_split('/[,;]+/', $raw) ?: [])));
        } elseif (is_array($raw)) {
            foreach ($raw as $t) {
                if (is_int($t) || (is_string($t) && ctype_digit($t))) {
                    if (!is_array($tagIds)) {
                        $tagIds = [];
                    }
                    $tagIds[] = (int)$t;
                } elseif (is_string($t) && trim($t) !== '') {
                    $names[] = trim($t);
                } elseif (is_array($t)) {
                    if (isset($t['id'])) {
                        if (!is_array($tagIds)) {
                            $tagIds = [];
                        }
                        $tagIds[] = (int)$t['id'];
                    } elseif (!empty($t['name']) || !empty($t['slug'])) {
                        $names[] = (string)($t['slug'] ?? $t['name']);
                    }
                }
            }
        }
        $ids = [];
        if (is_array($tagIds)) {
            foreach ($tagIds as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        if ($names !== [] && Database::tableExists('base_social_material_tags')) {
            foreach ($names as $name) {
                $slug = SocialMaterialTagsRepository::slugify($name);
                $row = SocialMaterialTagsRepository::findBySlug($slug);
                if ($row === null) {
                    // No such tag → empty result for AND filters.
                    $where[] = '0=1';

                    return;
                }
                $ids[(int)$row['id']] = (int)$row['id'];
            }
        }
        if ($ids === []) {
            // Legacy TAGS_JSON single-tag LIKE when dictionary empty / unavailable.
            if (is_string($raw) && trim($raw) !== '' && self::hasColumn('TAGS_JSON')
                && !Database::tableExists('base_social_material_tag_links')
            ) {
                $where[] = 'm.TAGS_JSON LIKE ?';
                $args[] = '%' . trim($raw) . '%';
            }

            return;
        }
        if (!Database::tableExists('base_social_material_tag_links')) {
            return;
        }
        // AND semantics: material must have every listed tag.
        foreach ($ids as $tid) {
            $where[] = 'EXISTS (SELECT 1 FROM base_social_material_tag_links l WHERE l.MATERIAL_ID = m.ID AND l.TAG_ID = ?)';
            $args[] = $tid;
        }
    }

    /**
     * @param list<array<string,mixed>> $items
     */
    private static function attachTagsAndUsage(array &$items): void
    {
        if ($items === []) {
            return;
        }
        $ids = [];
        foreach ($items as $item) {
            $ids[] = (int)($item['id'] ?? 0);
        }
        $tagMap = class_exists('SocialMaterialTagsRepository', false) || class_exists('SocialMaterialTagsRepository')
            ? SocialMaterialTagsRepository::forMaterials($ids)
            : [];
        $indirect = class_exists('SocialMaterialRelationsRepository', false) || class_exists('SocialMaterialRelationsRepository')
            ? SocialMaterialRelationsRepository::indirectlyUsedMap($ids)
            : [];
        foreach ($items as &$item) {
            $id = (int)($item['id'] ?? 0);
            $dictTags = $tagMap[$id] ?? [];
            if ($dictTags !== []) {
                $item['tags'] = $dictTags;
            } elseif (!empty($item['tags']) && is_array($item['tags'])) {
                // keep legacy string tags from TAGS_JSON
            } else {
                $item['tags'] = [];
            }
            $item['used_indirect'] = !empty($indirect[$id]);
            if ($item['used_indirect']) {
                $item['used'] = true;
            }
        }
        unset($item);
    }

    /** @param array<string,mixed> $data */
    private static function applyTagsInput(int $materialId, array $data, string $mode): void
    {
        if (!Database::tableExists('base_social_material_tag_links')) {
            return;
        }
        $tags = $data['tags'] ?? $data['tag_ids'] ?? [];
        if (is_string($tags)) {
            $tags = preg_split('/[,;\n]+/', $tags) ?: [];
        }
        if (!is_array($tags)) {
            $tags = [];
        }
        $mode = strtolower(trim($mode));
        if (!in_array($mode, ['add', 'remove', 'replace'], true)) {
            $mode = 'replace';
        }
        SocialMaterialTagsRepository::applyToMaterial($materialId, $tags, $mode, true);
    }

    /**
     * @param array<string,mixed> $item
     * @return array<string,mixed>
     */
    private static function normalizeBulkPatch(array $item): array
    {
        $allowed = [
            'summary', 'material_kind', 'editorial_status', 'editorial_reason',
            'priority', 'editorial_priority', 'editorial_score', 'editorial_notes',
            'fact_status', 'experience_at', 'last_verified_at', 'tags', 'tag_ids', 'tags_mode',
        ];
        $patch = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $item)) {
                $patch[$key] = $item[$key];
            }
        }
        if (isset($patch['editorial_status'])) {
            $es = trim((string)$patch['editorial_status']);
            if ($es !== '' && !in_array($es, self::EDITORIAL_STATUSES, true)) {
                throw new InvalidArgumentException('invalid editorial_status');
            }
        }
        if (isset($patch['material_kind'])) {
            $mk = trim((string)$patch['material_kind']);
            if ($mk !== '' && !in_array($mk, self::MATERIAL_KINDS, true)) {
                // allow custom kinds but keep length bound in write path
            }
        }
        if (isset($patch['fact_status'])) {
            $fs = trim((string)$patch['fact_status']);
            if ($fs !== '' && !in_array($fs, self::FACT_STATUSES, true)) {
                throw new InvalidArgumentException('invalid fact_status');
            }
        }

        return $patch;
    }

    private static function parseTs(mixed $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }
        $s = trim((string)$value);
        if ($s === '' || $s === '0') {
            return 0;
        }
        if (ctype_digit($s)) {
            return max(0, (int)$s);
        }
        $ts = strtotime($s);

        return $ts === false ? 0 : max(0, $ts);
    }
}
