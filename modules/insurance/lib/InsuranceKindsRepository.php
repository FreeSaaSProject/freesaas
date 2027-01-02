<?php
declare(strict_types=1);

final class InsuranceKindsRepository
{
    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return ['id' => 'ID', 'title' => 'TITLE', 'kind_type' => 'KIND_TYPE', 'enabled' => 'ENABLED'];
    }

    /**
     * @param array{q?:string,enabled?:string|null,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_insurance_kinds')) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(TITLE LIKE ? OR KIND_TYPE LIKE ? OR CAST(ID AS CHAR) = ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $q);
        }
        if (($opts['enabled'] ?? null) !== null && $opts['enabled'] !== '') {
            $where[] = 'ENABLED = ?';
            $params[] = (int)$opts['enabled'] ? 1 : 0;
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = Database::pdo()->prepare("SELECT COUNT(*) FROM base_insurance_kinds WHERE $sqlWhere");
        $stc->execute($params);
        $order = trim((string)($opts['order'] ?? '')) ?: 'TITLE ASC';
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT ID AS id, TITLE AS title, KIND_TYPE AS kind_type, ID_AGREEMENT AS id_agreement,
                       HAS_LIMITS AS has_limits, HAS_LETTERS AS has_letters, ENABLED AS enabled, DT AS dt
                FROM base_insurance_kinds WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);

        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => (int)$stc->fetchColumn()];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_insurance_kinds')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, TITLE AS title, KIND_TYPE AS kind_type, ID_AGREEMENT AS id_agreement,
                    HAS_LIMITS AS has_limits, HAS_LETTERS AS has_letters, ENABLED AS enabled, DT AS dt
             FROM base_insurance_kinds WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @return array<int,string> */
    public static function names(): array
    {
        if (!Database::tableExists('base_insurance_kinds')) {
            return [];
        }
        $out = [];
        foreach (Database::pdo()->query('SELECT ID, TITLE FROM base_insurance_kinds ORDER BY TITLE ASC')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int)$r['ID']] = (string)$r['TITLE'];
        }

        return $out;
    }

    /** @param array<string,mixed> $post */
    public static function dataFromPost(array $post): array
    {
        $title = trim((string)($post['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException(t('insurance.err.title_required'));
        }

        return [
            'title' => mb_substr($title, 0, 255),
            'kind_type' => mb_substr(trim((string)($post['kind_type'] ?? '')), 0, 64),
            'id_agreement' => max(0, (int)($post['id_agreement'] ?? 0)),
            'has_limits' => !empty($post['has_limits']) ? 1 : 0,
            'has_letters' => !empty($post['has_letters']) ? 1 : 0,
            'enabled' => array_key_exists('enabled', $post) ? (int)!empty($post['enabled']) : 1,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        Database::pdo()->prepare(
            'INSERT INTO base_insurance_kinds (TITLE, KIND_TYPE, ID_AGREEMENT, HAS_LIMITS, HAS_LETTERS, ENABLED, DT)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $data['title'], $data['kind_type'], $data['id_agreement'], $data['has_limits'],
            $data['has_letters'], $data['enabled'], time(),
        ]);

        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        Database::pdo()->prepare(
            'UPDATE base_insurance_kinds SET TITLE=?, KIND_TYPE=?, ID_AGREEMENT=?, HAS_LIMITS=?, HAS_LETTERS=?, ENABLED=?, DT=? WHERE ID=?'
        )->execute([
            $data['title'], $data['kind_type'], $data['id_agreement'], $data['has_limits'],
            $data['has_letters'], $data['enabled'], time(), $id,
        ]);
    }

    /** @param list<int> $ids */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === [] || !Database::tableExists('base_insurance_kinds')) {
            return 0;
        }
        $in = implode(',', $ids);
        Database::pdo()->exec("DELETE FROM base_insurance_kinds WHERE ID IN ($in)");

        return count($ids);
    }
}
