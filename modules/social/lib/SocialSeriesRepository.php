<?php
declare(strict_types=1);

/** Thematic publication series (many materials, ordered). */
final class SocialSeriesRepository
{
    /** @return array<string,mixed>|null */
    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_social_series')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, TITLE AS title, DESCRIPTION AS description, AUDIENCE AS audience,
                    ENABLED AS enabled, NUM AS num, DT_CREATE AS dt_create, DT_UPDATE AS dt_update
             FROM base_social_series WHERE ID = ?'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        return self::normalize($row);
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function listAll(bool $enabledOnly = false): array
    {
        if (!Database::tableExists('base_social_series')) {
            return [];
        }
        $sql = 'SELECT ID AS id, TITLE AS title, DESCRIPTION AS description, AUDIENCE AS audience,
                       ENABLED AS enabled, NUM AS num, DT_CREATE AS dt_create, DT_UPDATE AS dt_update
                FROM base_social_series';
        if ($enabledOnly) {
            $sql .= ' WHERE ENABLED = 1';
        }
        $sql .= ' ORDER BY NUM ASC, ID ASC';
        $st = Database::pdo()->query($sql);
        $out = [];
        while ($st && ($row = $st->fetch(PDO::FETCH_ASSOC))) {
            $item = self::normalize($row);
            $item['materials_count'] = self::materialsCount((int)$item['id']);
            $out[] = $item;
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    public static function materials(int $seriesId): array
    {
        if ($seriesId < 1 || !Database::tableExists('base_social_series_materials')) {
            return [];
        }
        $editorialExpr = Database::columnExists('base_social_materials', 'EDITORIAL_STATUS')
            ? 'm.EDITORIAL_STATUS'
            : "''";
        $st = Database::pdo()->prepare(
            'SELECT sm.MATERIAL_ID AS material_id, sm.NUM AS num, m.TITLE AS title,
                    m.STATUS AS status, ' . $editorialExpr . ' AS editorial_status
             FROM base_social_series_materials sm
             LEFT JOIN base_social_materials m ON m.ID = sm.MATERIAL_ID
             WHERE sm.SERIES_ID = ?
             ORDER BY sm.NUM ASC, sm.MATERIAL_ID ASC'
        );
        $st->execute([$seriesId]);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $out[] = [
                'material_id' => (int)$row['material_id'],
                'num' => (int)$row['num'],
                'title' => (string)($row['title'] ?? ''),
                'status' => (string)($row['status'] ?? ''),
                'editorial_status' => (string)($row['editorial_status'] ?? ''),
            ];
        }

        return $out;
    }

    /** @return list<array{id:int,title:string,num:int}> */
    public static function seriesForMaterial(int $materialId): array
    {
        if ($materialId < 1 || !Database::tableExists('base_social_series_materials')) {
            return [];
        }
        $st = Database::pdo()->prepare(
            'SELECT s.ID AS id, s.TITLE AS title, sm.NUM AS num
             FROM base_social_series_materials sm
             INNER JOIN base_social_series s ON s.ID = sm.SERIES_ID
             WHERE sm.MATERIAL_ID = ?
             ORDER BY s.NUM ASC, s.ID ASC'
        );
        $st->execute([$materialId]);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $out[] = [
                'id' => (int)$row['id'],
                'title' => (string)$row['title'],
                'num' => (int)$row['num'],
            ];
        }

        return $out;
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $now = time();
        Database::pdo()->prepare(
            'INSERT INTO base_social_series (TITLE, DESCRIPTION, AUDIENCE, ENABLED, NUM, DT_CREATE, DT_UPDATE)
             VALUES (?,?,?,?,?,?,?)'
        )->execute([
            substr(trim((string)($data['title'] ?? '')), 0, 255),
            (string)($data['description'] ?? ''),
            substr(trim((string)($data['audience'] ?? '')), 0, 255),
            !empty($data['enabled']) || !array_key_exists('enabled', $data) ? 1 : 0,
            (int)($data['num'] ?? 0),
            $now,
            $now,
        ]);
        $id = (int)Database::pdo()->lastInsertId();
        if (!empty($data['material_ids']) && is_array($data['material_ids'])) {
            self::setMaterials($id, $data['material_ids']);
        }

        return $id;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $row = self::find($id);
        if ($row === null) {
            throw new InvalidArgumentException('series not found');
        }
        Database::pdo()->prepare(
            'UPDATE base_social_series SET TITLE=?, DESCRIPTION=?, AUDIENCE=?, ENABLED=?, NUM=?, DT_UPDATE=?
             WHERE ID=?'
        )->execute([
            substr(trim((string)($data['title'] ?? $row['title'])), 0, 255),
            (string)($data['description'] ?? $row['description']),
            substr(trim((string)($data['audience'] ?? $row['audience'])), 0, 255),
            array_key_exists('enabled', $data) ? (!empty($data['enabled']) ? 1 : 0) : (int)$row['enabled'],
            array_key_exists('num', $data) ? (int)$data['num'] : (int)$row['num'],
            time(),
            $id,
        ]);
        if (array_key_exists('material_ids', $data) && is_array($data['material_ids'])) {
            self::setMaterials($id, $data['material_ids']);
        }
    }

    public static function delete(int $id): void
    {
        if ($id < 1) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_social_series_materials WHERE SERIES_ID = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM base_social_series WHERE ID = ?')->execute([$id]);
    }

    /**
     * @param list<int|array{material_id?:int,id?:int,num?:int}> $materials
     */
    public static function setMaterials(int $seriesId, array $materials): void
    {
        if ($seriesId < 1 || !Database::tableExists('base_social_series_materials')) {
            return;
        }
        Database::pdo()->prepare('DELETE FROM base_social_series_materials WHERE SERIES_ID = ?')->execute([$seriesId]);
        $ins = Database::pdo()->prepare(
            'INSERT INTO base_social_series_materials (SERIES_ID, MATERIAL_ID, NUM) VALUES (?,?,?)'
        );
        $num = 0;
        foreach ($materials as $item) {
            if (is_array($item)) {
                $mid = (int)($item['material_id'] ?? $item['id'] ?? 0);
                $n = array_key_exists('num', $item) ? (int)$item['num'] : $num;
            } else {
                $mid = (int)$item;
                $n = $num;
            }
            if ($mid < 1) {
                continue;
            }
            $ins->execute([$seriesId, $mid, $n]);
            $num = $n + 1;
        }
    }

    public static function materialsCount(int $seriesId): int
    {
        if ($seriesId < 1 || !Database::tableExists('base_social_series_materials')) {
            return 0;
        }
        $st = Database::pdo()->prepare('SELECT COUNT(*) FROM base_social_series_materials WHERE SERIES_ID = ?');
        $st->execute([$seriesId]);

        return (int)$st->fetchColumn();
    }

    /** @param array<string,mixed> $row */
    private static function normalize(array $row): array
    {
        $row['id'] = (int)$row['id'];
        $row['enabled'] = (int)$row['enabled'];
        $row['num'] = (int)$row['num'];
        $row['dt_create'] = (int)$row['dt_create'];
        $row['dt_update'] = (int)$row['dt_update'];
        $row['title'] = (string)($row['title'] ?? '');
        $row['description'] = (string)($row['description'] ?? '');
        $row['audience'] = (string)($row['audience'] ?? '');

        return $row;
    }
}
