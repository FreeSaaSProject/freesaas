<?php
declare(strict_types=1);

final class InsurancePoliciesRepository
{
    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return ['id' => 'ID', 'number' => 'NUMBER', 'date_to' => 'DATE_TO', 'invalid' => 'INVALID', 'enabled' => 'ENABLED'];
    }

    /**
     * @param array{q?:string,kind_id?:int,invalid?:string|null,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_insurance_policies')) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['1=1'];
        $params = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(p.SERIES LIKE ? OR p.NUMBER LIKE ? OR CAST(p.ID AS CHAR) = ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $q);
        }
        $kindId = (int)($opts['kind_id'] ?? 0);
        if ($kindId > 0) {
            $where[] = 'p.ID_KIND = ?';
            $params[] = $kindId;
        }
        if (($opts['invalid'] ?? null) !== null && $opts['invalid'] !== '') {
            $where[] = 'p.INVALID = ?';
            $params[] = (int)$opts['invalid'] ? 1 : 0;
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = Database::pdo()->prepare("SELECT COUNT(*) FROM base_insurance_policies p WHERE $sqlWhere");
        $stc->execute($params);
        $order = trim((string)($opts['order'] ?? '')) ?: 'p.ID DESC';
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT p.ID AS id, p.ID_KIND AS id_kind, p.ID_CLIENT AS id_client, p.SERIES AS series, p.NUMBER AS number,
                       p.DATE_FROM AS date_from, p.DATE_TO AS date_to, p.INVALID AS invalid, p.ENABLED AS enabled, p.DT AS dt,
                       k.TITLE AS kind_title
                FROM base_insurance_policies p
                LEFT JOIN base_insurance_kinds k ON k.ID = p.ID_KIND
                WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);

        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => (int)$stc->fetchColumn()];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_insurance_policies')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_KIND AS id_kind, ID_CLIENT AS id_client, SERIES AS series, NUMBER AS number,
                    DATE_FROM AS date_from, DATE_TO AS date_to, INVALID AS invalid, ENABLED AS enabled, DT AS dt
             FROM base_insurance_policies WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @param array<string,mixed> $post */
    public static function dataFromPost(array $post): array
    {
        $number = trim((string)($post['number'] ?? ''));
        if ($number === '') {
            throw new InvalidArgumentException(t('insurance.err.number_required'));
        }
        $from = trim((string)($post['date_from'] ?? ''));
        $to = trim((string)($post['date_to'] ?? ''));

        return [
            'id_kind' => max(0, (int)($post['id_kind'] ?? 0)),
            'id_client' => max(0, (int)($post['id_client'] ?? 0)),
            'series' => mb_substr(trim((string)($post['series'] ?? '')), 0, 32),
            'number' => mb_substr($number, 0, 64),
            'date_from' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1 ? $from : null,
            'date_to' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1 ? $to : null,
            'invalid' => !empty($post['invalid']) ? 1 : 0,
            'enabled' => array_key_exists('enabled', $post) ? (int)!empty($post['enabled']) : 1,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        Database::pdo()->prepare(
            'INSERT INTO base_insurance_policies (ID_KIND, ID_CLIENT, SERIES, NUMBER, DATE_FROM, DATE_TO, INVALID, ENABLED, DT)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $data['id_kind'], $data['id_client'], $data['series'], $data['number'],
            $data['date_from'], $data['date_to'], $data['invalid'], $data['enabled'], time(),
        ]);

        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        Database::pdo()->prepare(
            'UPDATE base_insurance_policies SET ID_KIND=?, ID_CLIENT=?, SERIES=?, NUMBER=?, DATE_FROM=?, DATE_TO=?, INVALID=?, ENABLED=?, DT=? WHERE ID=?'
        )->execute([
            $data['id_kind'], $data['id_client'], $data['series'], $data['number'],
            $data['date_from'], $data['date_to'], $data['invalid'], $data['enabled'], time(), $id,
        ]);
    }

    /** @param list<int> $ids */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === [] || !Database::tableExists('base_insurance_policies')) {
            return 0;
        }
        $in = implode(',', $ids);
        Database::pdo()->exec("DELETE FROM base_insurance_policies WHERE ID IN ($in)");

        return count($ids);
    }

    /** Kind ids that actually appear in the policy list. @return list<int> */
    public static function usedKindIds(): array
    {
        if (!Database::tableExists('base_insurance_policies')) {
            return [];
        }
        $ids = [];
        foreach (Database::pdo()->query('SELECT DISTINCT ID_KIND FROM base_insurance_policies WHERE ID_KIND > 0')->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
            $ids[] = (int)$id;
        }

        return $ids;
    }
}
