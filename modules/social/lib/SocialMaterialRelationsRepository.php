<?php
declare(strict_types=1);

/** Typed links between editorial materials. */
final class SocialMaterialRelationsRepository
{
    public const TYPES = [
        'related',
        'duplicate',
        'part_of',
        'follow_up',
        'depends_on',
        'supersedes',
        'evidence_for',
    ];

    /** Symmetric types: one row per unordered pair (lower id = source). */
    public const SYMMETRIC = ['related', 'duplicate'];

    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_material_relations')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, SOURCE_MATERIAL_ID AS source_material_id, TARGET_MATERIAL_ID AS target_material_id,
                    RELATION_TYPE AS relation_type, NOTES AS notes, DT_CREATE AS created_at, CREATED_BY AS created_by
             FROM base_social_material_relations WHERE ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ? self::normalize($row) : null;
    }

    /**
     * @param array<string,mixed> $filters
     * @return list<array<string,mixed>>
     */
    public static function list(array $filters = [], int $limit = 200, int $offset = 0): array
    {
        if (!Database::tableExists('base_social_material_relations')) {
            return [];
        }
        $where = ['1=1'];
        $args = [];
        $mid = (int)($filters['material_id'] ?? 0);
        if ($mid > 0) {
            $where[] = '(r.SOURCE_MATERIAL_ID = ? OR r.TARGET_MATERIAL_ID = ?)';
            $args[] = $mid;
            $args[] = $mid;
        }
        $src = (int)($filters['source_material_id'] ?? 0);
        if ($src > 0) {
            $where[] = 'r.SOURCE_MATERIAL_ID = ?';
            $args[] = $src;
        }
        $tgt = (int)($filters['target_material_id'] ?? 0);
        if ($tgt > 0) {
            $where[] = 'r.TARGET_MATERIAL_ID = ?';
            $args[] = $tgt;
        }
        $type = trim((string)($filters['relation_type'] ?? $filters['type'] ?? ''));
        if ($type !== '' && in_array($type, self::TYPES, true)) {
            $where[] = 'r.RELATION_TYPE = ?';
            $args[] = $type;
        }
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $sql = 'SELECT r.ID AS id, r.SOURCE_MATERIAL_ID AS source_material_id, r.TARGET_MATERIAL_ID AS target_material_id,
                       r.RELATION_TYPE AS relation_type, r.NOTES AS notes, r.DT_CREATE AS created_at, r.CREATED_BY AS created_by,
                       ms.TITLE AS source_title, mt.TITLE AS target_title
                FROM base_social_material_relations r
                LEFT JOIN base_social_materials ms ON ms.ID = r.SOURCE_MATERIAL_ID
                LEFT JOIN base_social_materials mt ON mt.ID = r.TARGET_MATERIAL_ID
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY r.ID DESC
                LIMIT ' . $limit . ' OFFSET ' . $offset;
        $st = Database::pdo()->prepare($sql);
        $st->execute($args);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $item = self::normalize($row);
            $item['source_title'] = (string)($row['source_title'] ?? '');
            $item['target_title'] = (string)($row['target_title'] ?? '');
            $out[] = $item;
        }

        return $out;
    }

    /**
     * Direct + reverse edges for a material card / materials.get.
     *
     * @return list<array<string,mixed>>
     */
    public static function forMaterial(int $materialId): array
    {
        if ($materialId < 1 || !Database::tableExists('base_social_material_relations')) {
            return [];
        }
        $rows = self::list(['material_id' => $materialId], 500, 0);
        $out = [];
        foreach ($rows as $row) {
            $src = (int)$row['source_material_id'];
            $tgt = (int)$row['target_material_id'];
            $outgoing = $src === $materialId;
            $otherId = $outgoing ? $tgt : $src;
            $otherTitle = $outgoing ? (string)$row['target_title'] : (string)$row['source_title'];
            $out[] = [
                'id' => (int)$row['id'],
                'direction' => $outgoing ? 'out' : 'in',
                'relation_type' => (string)$row['relation_type'],
                'other_material_id' => $otherId,
                'other_title' => $otherTitle,
                'source_material_id' => $src,
                'target_material_id' => $tgt,
                'notes' => (string)$row['notes'],
                'created_at' => (int)$row['created_at'],
                'created_by' => (int)$row['created_by'],
            ];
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
        if ($materialIds === [] || !Database::tableExists('base_social_material_relations')) {
            return $map;
        }
        $ph = implode(',', array_fill(0, count($materialIds), '?'));
        $st = Database::pdo()->prepare(
            'SELECT r.ID AS id, r.SOURCE_MATERIAL_ID AS source_material_id, r.TARGET_MATERIAL_ID AS target_material_id,
                    r.RELATION_TYPE AS relation_type, r.NOTES AS notes, r.DT_CREATE AS created_at, r.CREATED_BY AS created_by,
                    ms.TITLE AS source_title, mt.TITLE AS target_title
             FROM base_social_material_relations r
             LEFT JOIN base_social_materials ms ON ms.ID = r.SOURCE_MATERIAL_ID
             LEFT JOIN base_social_materials mt ON mt.ID = r.TARGET_MATERIAL_ID
             WHERE r.SOURCE_MATERIAL_ID IN (' . $ph . ') OR r.TARGET_MATERIAL_ID IN (' . $ph . ')'
        );
        $st->execute(array_merge($materialIds, $materialIds));
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $norm = self::normalize($row);
            $src = (int)$norm['source_material_id'];
            $tgt = (int)$norm['target_material_id'];
            foreach ([$src, $tgt] as $mid) {
                if (!isset($map[$mid])) {
                    continue;
                }
                $outgoing = $src === $mid;
                $map[$mid][] = [
                    'id' => (int)$norm['id'],
                    'direction' => $outgoing ? 'out' : 'in',
                    'relation_type' => (string)$norm['relation_type'],
                    'other_material_id' => $outgoing ? $tgt : $src,
                    'other_title' => $outgoing ? (string)($row['target_title'] ?? '') : (string)($row['source_title'] ?? ''),
                    'source_material_id' => $src,
                    'target_material_id' => $tgt,
                    'notes' => (string)$norm['notes'],
                    'created_at' => (int)$norm['created_at'],
                    'created_by' => (int)$norm['created_by'],
                ];
            }
        }

        return $map;
    }

    /**
     * @param array<string,mixed> $data
     * @return array{ok:bool,id?:int,error?:string,relation?:array<string,mixed>}
     */
    public static function create(array $data): array
    {
        if (!Database::tableExists('base_social_material_relations')) {
            return ['ok' => false, 'error' => 'relations table missing'];
        }
        $src = (int)($data['source_material_id'] ?? $data['source_id'] ?? 0);
        $tgt = (int)($data['target_material_id'] ?? $data['target_id'] ?? 0);
        $type = trim((string)($data['relation_type'] ?? $data['type'] ?? 'related'));
        $notes = trim((string)($data['notes'] ?? ''));
        if (!in_array($type, self::TYPES, true)) {
            return ['ok' => false, 'error' => 'invalid relation_type'];
        }
        if ($src < 1 || $tgt < 1) {
            return ['ok' => false, 'error' => 'source_material_id and target_material_id required'];
        }
        if ($src === $tgt) {
            return ['ok' => false, 'error' => 'self-reference not allowed'];
        }
        if (SocialMaterialsRepository::find($src) === null || SocialMaterialsRepository::find($tgt) === null) {
            return ['ok' => false, 'error' => 'material not found'];
        }
        if (in_array($type, self::SYMMETRIC, true) && $src > $tgt) {
            [$src, $tgt] = [$tgt, $src];
        }
        if ($type === 'part_of' && self::wouldCreatePartOfCycle($src, $tgt)) {
            return ['ok' => false, 'error' => 'part_of cycle'];
        }
        $existing = self::findPair($src, $tgt, $type);
        if ($existing !== null) {
            return ['ok' => false, 'error' => 'duplicate relation', 'id' => (int)$existing['id'], 'relation' => $existing];
        }
        $actor = SocialJournal::resolveActor();
        $createdBy = (int)($data['created_by'] ?? $actor['id'] ?? 0);
        Database::pdo()->prepare(
            'INSERT INTO base_social_material_relations
             (SOURCE_MATERIAL_ID, TARGET_MATERIAL_ID, RELATION_TYPE, NOTES, DT_CREATE, CREATED_BY)
             VALUES (?,?,?,?,?,?)'
        )->execute([$src, $tgt, $type, $notes !== '' ? substr($notes, 0, 2000) : null, time(), $createdBy]);
        $id = (int)Database::pdo()->lastInsertId();
        SocialJournal::log('material.relation.create', 'material', $src, [
            'relation_id' => $id,
            'target_material_id' => $tgt,
            'relation_type' => $type,
        ]);
        $rel = self::find($id);

        return ['ok' => true, 'id' => $id, 'relation' => $rel];
    }

    /**
     * @param list<array<string,mixed>> $items
     * @return list<array{ok:bool,id?:int,error?:string,source_material_id?:int,target_material_id?:int,relation_type?:string}>
     */
    public static function bulkCreate(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                $out[] = ['ok' => false, 'error' => 'invalid item'];
                continue;
            }
            $res = self::create($item);
            $out[] = [
                'ok' => !empty($res['ok']),
                'id' => $res['id'] ?? null,
                'error' => $res['error'] ?? null,
                'source_material_id' => (int)($item['source_material_id'] ?? $item['source_id'] ?? 0),
                'target_material_id' => (int)($item['target_material_id'] ?? $item['target_id'] ?? 0),
                'relation_type' => (string)($item['relation_type'] ?? $item['type'] ?? ''),
            ];
        }

        return $out;
    }

    public static function delete(int $id): bool
    {
        if ($id < 1 || !Database::tableExists('base_social_material_relations')) {
            return false;
        }
        $row = self::find($id);
        if ($row === null) {
            return false;
        }
        Database::pdo()->prepare('DELETE FROM base_social_material_relations WHERE ID = ?')->execute([$id]);
        SocialJournal::log('material.relation.delete', 'material', (int)$row['source_material_id'], [
            'relation_id' => $id,
            'target_material_id' => (int)$row['target_material_id'],
            'relation_type' => (string)$row['relation_type'],
        ]);

        return true;
    }

    /**
     * Ancestor material ids via outgoing part_of (source part_of target → walk to targets).
     *
     * @return list<int>
     */
    public static function partOfAncestors(int $materialId, int $maxDepth = 20): array
    {
        if ($materialId < 1 || !Database::tableExists('base_social_material_relations')) {
            return [];
        }
        $seen = [];
        $frontier = [$materialId];
        $depth = 0;
        while ($frontier !== [] && $depth < $maxDepth) {
            $ph = implode(',', array_fill(0, count($frontier), '?'));
            $st = Database::pdo()->prepare(
                'SELECT TARGET_MATERIAL_ID AS id FROM base_social_material_relations
                 WHERE RELATION_TYPE = \'part_of\' AND SOURCE_MATERIAL_ID IN (' . $ph . ')'
            );
            $st->execute($frontier);
            $next = [];
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $id = (int)$row['id'];
                if ($id < 1 || isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = $id;
                $next[] = $id;
            }
            $frontier = $next;
            $depth++;
        }

        return array_values($seen);
    }

    /**
     * Materials that are used indirectly because they (transitively) part_of a material with posts.
     *
     * @param list<int> $materialIds
     * @return array<int,bool>
     */
    public static function indirectlyUsedMap(array $materialIds): array
    {
        $materialIds = array_values(array_unique(array_filter(array_map('intval', $materialIds), static fn (int $id): bool => $id > 0)));
        $map = [];
        foreach ($materialIds as $id) {
            $map[$id] = false;
        }
        if ($materialIds === [] || !Database::tableExists('base_social_posts')) {
            return $map;
        }
        foreach ($materialIds as $id) {
            $ancestors = self::partOfAncestors($id);
            if ($ancestors === []) {
                continue;
            }
            $ph = implode(',', array_fill(0, count($ancestors), '?'));
            $st = Database::pdo()->prepare(
                'SELECT COUNT(*) FROM base_social_posts WHERE MATERIAL_ID IN (' . $ph . ')'
            );
            $st->execute($ancestors);
            $map[$id] = ((int)$st->fetchColumn()) > 0;
        }

        return $map;
    }

    private static function wouldCreatePartOfCycle(int $sourceId, int $targetId): bool
    {
        // source part_of target: cycle if target already reaches source via part_of.
        if ($sourceId === $targetId) {
            return true;
        }
        $ancestors = self::partOfAncestors($targetId);
        return isset(array_flip($ancestors)[$sourceId]);
    }

    /** @return array<string,mixed>|null */
    private static function findPair(int $src, int $tgt, string $type): ?array
    {
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, SOURCE_MATERIAL_ID AS source_material_id, TARGET_MATERIAL_ID AS target_material_id,
                    RELATION_TYPE AS relation_type, NOTES AS notes, DT_CREATE AS created_at, CREATED_BY AS created_by
             FROM base_social_material_relations
             WHERE SOURCE_MATERIAL_ID = ? AND TARGET_MATERIAL_ID = ? AND RELATION_TYPE = ?
             LIMIT 1'
        );
        $st->execute([$src, $tgt, $type]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ? self::normalize($row) : null;
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'source_material_id' => (int)$row['source_material_id'],
            'target_material_id' => (int)$row['target_material_id'],
            'relation_type' => (string)$row['relation_type'],
            'notes' => (string)($row['notes'] ?? ''),
            'created_at' => (int)($row['created_at'] ?? 0),
            'created_by' => (int)($row['created_by'] ?? 0),
        ];
    }
}
