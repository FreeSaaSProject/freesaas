<?php
declare(strict_types=1);

final class CrmCompanyTagsRepository
{
    public static function tableReady(): bool
    {
        return Database::tableExists('base_crm_company_tags');
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'id',
            'name' => 'name',
            'enabled' => 'enabled',
            'created_at' => 'created_at',
        ];
    }

    /**
     * @param array{q?:string,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!self::tableReady()) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(name LIKE ? OR CAST(id AS CHAR) = ?)';
            $params[] = '%' . $q . '%';
            $params[] = $q;
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_crm_company_tags WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? ''));
        if ($order === '') {
            $order = 'name ASC';
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT id, name, enabled, created_at
                FROM base_crm_company_tags WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /** @return array<int,string> id => name */
    public static function names(bool $enabledOnly = false): array
    {
        if (!self::tableReady()) {
            return [];
        }
        $sql = 'SELECT id, name FROM base_crm_company_tags';
        if ($enabledOnly) {
            $sql .= ' WHERE enabled = 1';
        }
        $sql .= ' ORDER BY name ASC';
        $out = [];
        foreach (Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int)$r['id']] = (string)$r['name'];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !self::tableReady()) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT id, name, enabled, created_at FROM base_crm_company_tags WHERE id = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * @param array<string,mixed> $post
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post): array
    {
        $name = trim((string)($post['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException(t('crm.tag.err.name_required'));
        }
        if (mb_strlen($name) > 200) {
            throw new InvalidArgumentException(t('crm.tag.err.name_too_long'));
        }
        return [
            'name' => $name,
            'enabled' => !empty($post['enabled']) ? 1 : 0,
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $st = Database::pdo()->prepare(
            'INSERT INTO base_crm_company_tags (name, enabled, created_at) VALUES (?, ?, ?)'
        );
        $st->execute([(string)$data['name'], (int)$data['enabled'], time()]);
        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Invalid tag id');
        }
        Database::pdo()->prepare(
            'UPDATE base_crm_company_tags SET name = ?, enabled = ? WHERE id = ?'
        )->execute([(string)$data['name'], (int)$data['enabled'], $id]);
    }

    /**
     * @param list<int> $ids
     * @return int deleted count
     */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !self::tableReady()) {
            return 0;
        }
        $pdo = Database::pdo();
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if (Database::tableExists('base_crm_company_tag_links')) {
            $pdo->prepare("DELETE FROM base_crm_company_tag_links WHERE tag_id IN ($placeholders)")->execute($ids);
        }
        $st = $pdo->prepare("DELETE FROM base_crm_company_tags WHERE id IN ($placeholders)");
        $st->execute($ids);
        return $st->rowCount();
    }
}
