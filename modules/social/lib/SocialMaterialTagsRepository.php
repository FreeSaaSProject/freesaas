<?php
declare(strict_types=1);

/** Internal thematic tags for materials (not public post hashtags). */
final class SocialMaterialTagsRepository
{
    public const TYPES = ['technology', 'domain', 'experience_type', 'other'];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_material_tags')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name, SLUG AS slug, TAG_TYPE AS tag_type, NOTES AS notes,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update
             FROM base_social_material_tags WHERE ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ? self::normalize($row) : null;
    }

    /** @return array<string,mixed>|null */
    public static function findBySlug(string $slug): ?array
    {
        $slug = self::slugify($slug);
        if ($slug === '' || !Database::tableExists('base_social_material_tags')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name, SLUG AS slug, TAG_TYPE AS tag_type, NOTES AS notes,
                    DT_CREATE AS dt_create, DT_UPDATE AS dt_update
             FROM base_social_material_tags WHERE SLUG = ? LIMIT 1'
        );
        $st->execute([$slug]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ? self::normalize($row) : null;
    }

    /**
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public static function listAll(array $filters = []): array
    {
        if (!Database::tableExists('base_social_material_tags')) {
            return [];
        }
        $where = ['1=1'];
        $args = [];
        $type = trim((string)($filters['tag_type'] ?? $filters['type'] ?? ''));
        if ($type !== '' && in_array($type, self::TYPES, true)) {
            $where[] = 't.TAG_TYPE = ?';
            $args[] = $type;
        }
        $q = trim((string)($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(t.NAME LIKE ? OR t.SLUG LIKE ? OR t.NOTES LIKE ?)';
            $like = '%' . $q . '%';
            array_push($args, $like, $like, $like);
        }
        $sql = 'SELECT t.ID AS id, t.NAME AS name, t.SLUG AS slug, t.TAG_TYPE AS tag_type, t.NOTES AS notes,
                       t.DT_CREATE AS dt_create, t.DT_UPDATE AS dt_update,
                       (SELECT COUNT(*) FROM base_social_material_tag_links l WHERE l.TAG_ID = t.ID) AS materials_count
                FROM base_social_material_tags t
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY t.TAG_TYPE ASC, t.NAME ASC';
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $item = self::normalize($row);
            $item['materials_count'] = (int)($row['materials_count'] ?? 0);
            $out[] = $item;
        }

        return $out;
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        if (!Database::tableExists('base_social_material_tags')) {
            throw new RuntimeException('material tags table missing');
        }
        $name = trim((string)($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('name required');
        }
        $slug = trim((string)($data['slug'] ?? ''));
        $slug = $slug !== '' ? self::slugify($slug) : self::slugify($name);
        if ($slug === '') {
            throw new InvalidArgumentException('slug empty');
        }
        if (self::findBySlug($slug) !== null) {
            throw new InvalidArgumentException('duplicate slug');
        }
        $type = trim((string)($data['tag_type'] ?? $data['type'] ?? 'other'));
        if (!in_array($type, self::TYPES, true)) {
            $type = 'other';
        }
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_social_material_tags (NAME, SLUG, TAG_TYPE, NOTES, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,?,?)'
        )->execute([
            substr($name, 0, 128),
            substr($slug, 0, 128),
            $type,
            (string)($data['notes'] ?? ''),
            $now,
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        SocialJournal::log('material_tag.create', 'material_tag', $id, ['slug' => $slug, 'tag_type' => $type]);

        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('tag not found');
        }
        $name = array_key_exists('name', $data) ? trim((string)$data['name']) : (string)$row['name'];
        if ($name === '') {
            throw new InvalidArgumentException('name required');
        }
        $slug = array_key_exists('slug', $data) ? self::slugify((string)$data['slug']) : (string)$row['slug'];
        if ($slug === '') {
            $slug = self::slugify($name);
        }
        $existing = self::findBySlug($slug);
        if ($existing !== null && (int)$existing['id'] !== $id) {
            throw new InvalidArgumentException('duplicate slug');
        }
        $type = array_key_exists('tag_type', $data) || array_key_exists('type', $data)
            ? trim((string)($data['tag_type'] ?? $data['type'] ?? 'other'))
            : (string)$row['tag_type'];
        if (!in_array($type, self::TYPES, true)) {
            $type = 'other';
        }
        $notes = array_key_exists('notes', $data) ? (string)$data['notes'] : (string)$row['notes'];
        Database::pdo()->prepare(
            'UPDATE base_social_material_tags SET NAME=?, SLUG=?, TAG_TYPE=?, NOTES=?, DT_UPDATE=? WHERE ID=?'
        )->execute([substr($name, 0, 128), substr($slug, 0, 128), $type, $notes, time(), $id]);
        SocialJournal::log('material_tag.update', 'material_tag', $id, ['slug' => $slug]);
    }

    public static function delete(int $id): void
    {
        if ($id < 1 || !Database::tableExists('base_social_material_tags')) {
            return;
        }
        if (Database::tableExists('base_social_material_tag_links')) {
            Database::pdo()->prepare('DELETE FROM base_social_material_tag_links WHERE TAG_ID = ?')->execute([$id]);
        }
        Database::pdo()->prepare('DELETE FROM base_social_material_tags WHERE ID = ?')->execute([$id]);
        SocialJournal::log('material_tag.delete', 'material_tag', $id, []);
    }

    /**
     * Merge source tag into target: move links, drop source.
     *
     * @return array{ok:bool,target_id:int,merged_links:int}
     */
    public static function merge(int $sourceId, int $targetId): array
    {
        if ($sourceId < 1 || $targetId < 1 || $sourceId === $targetId) {
            throw new InvalidArgumentException('invalid merge ids');
        }
        $src = self::find($sourceId);
        $dst = self::find($targetId);
        if ($src === null || $dst === null) {
            throw new InvalidArgumentException('tag not found');
        }
        $merged = 0;
        if (Database::tableExists('base_social_material_tag_links')) {
            $st = Database::pdo()->prepare(
                'SELECT MATERIAL_ID FROM base_social_material_tag_links WHERE TAG_ID = ?'
            );
            $st->execute([$sourceId]);
            $ins = Database::pdo()->prepare(
                'INSERT IGNORE INTO base_social_material_tag_links (MATERIAL_ID, TAG_ID, DT_CREATE) VALUES (?,?,?)'
            );
            $now = time();
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $ins->execute([(int)$row['MATERIAL_ID'], $targetId, $now]);
                $merged += $ins->rowCount() > 0 ? 1 : 0;
            }
            Database::pdo()->prepare('DELETE FROM base_social_material_tag_links WHERE TAG_ID = ?')->execute([$sourceId]);
        }
        Database::pdo()->prepare('DELETE FROM base_social_material_tags WHERE ID = ?')->execute([$sourceId]);
        SocialJournal::log('material_tag.merge', 'material_tag', $targetId, [
            'source_id' => $sourceId,
            'merged_links' => $merged,
        ]);

        return ['ok' => true, 'target_id' => $targetId, 'merged_links' => $merged];
    }

    /**
     * Resolve names/ids/slugs to tag ids (create missing names when $createMissing).
     *
     * @param list<int|string|array<string,mixed>> $tags
     * @return list<int>
     */
    public static function resolveIds(array $tags, bool $createMissing = true, string $defaultType = 'other'): array
    {
        $ids = [];
        foreach ($tags as $item) {
            if (is_int($item) || (is_string($item) && ctype_digit($item))) {
                $id = (int)$item;
                if ($id > 0 && self::find($id) !== null) {
                    $ids[$id] = $id;
                }
                continue;
            }
            $name = '';
            $type = $defaultType;
            $slug = '';
            if (is_array($item)) {
                $name = trim((string)($item['name'] ?? ''));
                $slug = trim((string)($item['slug'] ?? ''));
                $type = trim((string)($item['tag_type'] ?? $item['type'] ?? $defaultType));
                if (isset($item['id']) && (int)$item['id'] > 0) {
                    $id = (int)$item['id'];
                    if (self::find($id) !== null) {
                        $ids[$id] = $id;
                    }
                    continue;
                }
            } else {
                $name = trim((string)$item);
            }
            if ($slug === '' && $name !== '') {
                $slug = self::slugify($name);
            } elseif ($slug !== '') {
                $slug = self::slugify($slug);
            }
            if ($slug === '') {
                continue;
            }
            $existing = self::findBySlug($slug);
            if ($existing !== null) {
                $ids[(int)$existing['id']] = (int)$existing['id'];
                continue;
            }
            if (!$createMissing || $name === '') {
                continue;
            }
            if (!in_array($type, self::TYPES, true)) {
                $type = 'other';
            }
            $id = self::create(['name' => $name, 'slug' => $slug, 'tag_type' => $type]);
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /** @return list<array<string,mixed>> */
    public static function forMaterial(int $materialId): array
    {
        if ($materialId < 1 || !Database::tableExists('base_social_material_tag_links')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT t.ID AS id, t.NAME AS name, t.SLUG AS slug, t.TAG_TYPE AS tag_type, t.NOTES AS notes,
                    t.DT_CREATE AS dt_create, t.DT_UPDATE AS dt_update
             FROM base_social_material_tag_links l
             INNER JOIN base_social_material_tags t ON t.ID = l.TAG_ID
             WHERE l.MATERIAL_ID = ?
             ORDER BY t.TAG_TYPE ASC, t.NAME ASC'
        );
        $st->execute([$materialId]);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $out[] = self::normalize($row);
        }

        return $out;
    }

    /**
     * @param list<int> $materialIds
     * @return array<int,list<array<string,mixed>>>
     */
    public static function forMaterials(array $materialIds): array
    {
        $materialIds = array_values(array_unique(array_filter(array_map('intval', $materialIds), static fn (int $id): bool => $id > 0)));
        $map = [];
        foreach ($materialIds as $id) {
            $map[$id] = [];
        }
        if ($materialIds === [] || !Database::tableExists('base_social_material_tag_links')) {
            return $map;
        }
        $ph = implode(',', array_fill(0, count($materialIds), '?'));
        $st = Database::pdo()->prepare(
            'SELECT l.MATERIAL_ID AS material_id, t.ID AS id, t.NAME AS name, t.SLUG AS slug,
                    t.TAG_TYPE AS tag_type, t.NOTES AS notes, t.DT_CREATE AS dt_create, t.DT_UPDATE AS dt_update
             FROM base_social_material_tag_links l
             INNER JOIN base_social_material_tags t ON t.ID = l.TAG_ID
             WHERE l.MATERIAL_ID IN (' . $ph . ')
             ORDER BY t.TAG_TYPE ASC, t.NAME ASC'
        );
        $st->execute($materialIds);
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $mid = (int)$row['material_id'];
            unset($row['material_id']);
            $map[$mid][] = self::normalize($row);
        }

        return $map;
    }

    /**
     * @param list<int|string|array<string,mixed>> $tags
     * @param 'add'|'remove'|'replace' $mode
     */
    public static function applyToMaterial(int $materialId, array $tags, string $mode = 'replace', bool $createMissing = true): void
    {
        if ($materialId < 1 || !Database::tableExists('base_social_material_tag_links')) {
            return;
        }
        $mode = strtolower($mode);
        if (!in_array($mode, ['add', 'remove', 'replace'], true)) {
            $mode = 'replace';
        }
        $ids = self::resolveIds($tags, $createMissing && $mode !== 'remove');
        $now = time();
        if ($mode === 'replace') {
            Database::pdo()->prepare('DELETE FROM base_social_material_tag_links WHERE MATERIAL_ID = ?')->execute([$materialId]);
            $ins = Database::pdo()->prepare(
                'INSERT IGNORE INTO base_social_material_tag_links (MATERIAL_ID, TAG_ID, DT_CREATE) VALUES (?,?,?)'
            );
            foreach ($ids as $tid) {
                $ins->execute([$materialId, $tid, $now]);
            }
        } elseif ($mode === 'add') {
            $ins = Database::pdo()->prepare(
                'INSERT IGNORE INTO base_social_material_tag_links (MATERIAL_ID, TAG_ID, DT_CREATE) VALUES (?,?,?)'
            );
            foreach ($ids as $tid) {
                $ins->execute([$materialId, $tid, $now]);
            }
        } else { // remove
            if ($ids === []) {
                return;
            }
            $ph = implode(',', array_fill(0, count($ids), '?'));
            Database::pdo()->prepare(
                'DELETE FROM base_social_material_tag_links WHERE MATERIAL_ID = ? AND TAG_ID IN (' . $ph . ')'
            )->execute(array_merge([$materialId], $ids));
        }
        self::syncTagsJson($materialId);
    }

    public static function syncTagsJson(int $materialId): void
    {
        if ($materialId < 1 || !Database::columnExists('base_social_materials', 'TAGS_JSON')) {
            return;
        }
        $tags = self::forMaterial($materialId);
        $names = array_values(array_map(static fn (array $t): string => (string)$t['name'], $tags));
        $json = $names === [] ? null : json_encode($names, JSON_UNESCAPED_UNICODE);
        Database::pdo()->prepare('UPDATE base_social_materials SET TAGS_JSON = ? WHERE ID = ?')->execute([$json, $materialId]);
    }

    public static function slugify(string $value): string
    {
        $value = trim(mb_strtolower($value));
        $value = preg_replace('/[^\p{L}\p{N}]+/u', '-', $value) ?? $value;
        $value = trim(preg_replace('/-+/', '-', $value) ?? $value, '-');

        return substr($value, 0, 128);
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['dt_create'] = (int)($row['dt_create'] ?? 0);
        $row['dt_update'] = (int)($row['dt_update'] ?? 0);
        $row['name'] = (string)($row['name'] ?? '');
        $row['slug'] = (string)($row['slug'] ?? '');
        $row['tag_type'] = (string)($row['tag_type'] ?? 'other');
        if (!in_array($row['tag_type'], self::TYPES, true)) {
            $row['tag_type'] = 'other';
        }
        $row['notes'] = (string)($row['notes'] ?? '');

        return $row;
    }
}
