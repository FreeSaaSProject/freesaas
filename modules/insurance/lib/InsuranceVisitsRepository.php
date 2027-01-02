<?php
declare(strict_types=1);

final class InsuranceVisitsRepository
{
    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return ['id' => 'ID', 'dt' => 'DT', 'summ' => 'SUMM', 'pay_company' => 'PAY_COMPANY'];
    }

    /**
     * @param array{q?:string,not_by_policy?:string|null,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_insurance_visits')) {
            return ['items' => [], 'total' => 0];
        }
        $where = ['CANCELLED = 0'];
        $params = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(COUNTERPARTY_KEY LIKE ? OR CAST(ID AS CHAR) = ? OR CAST(ID_CLIENT AS CHAR) = ?)';
            array_push($params, '%' . $q . '%', $q, $q);
        }
        if (($opts['not_by_policy'] ?? null) !== null && $opts['not_by_policy'] !== '') {
            $where[] = 'NOT_BY_POLICY = ?';
            $params[] = (int)$opts['not_by_policy'] ? 1 : 0;
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = Database::pdo()->prepare("SELECT COUNT(*) FROM base_insurance_visits WHERE $sqlWhere");
        $stc->execute($params);
        $order = trim((string)($opts['order'] ?? '')) ?: 'DT DESC';
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT ID AS id, DT AS dt, ID_CLIENT AS id_client, ID_BRANCH AS id_branch, SUMM AS summ,
                       PAY_COMPANY AS pay_company, COUNTERPARTY_KEY AS counterparty_key,
                       NOT_BY_POLICY AS not_by_policy, NOT_BY_POLICY_SUM AS not_by_policy_sum, CANCELLED AS cancelled
                FROM base_insurance_visits WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);

        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => (int)$stc->fetchColumn()];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_insurance_visits')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, DT AS dt, ID_CLIENT AS id_client, ID_BRANCH AS id_branch, SUMM AS summ,
                    PAY_COMPANY AS pay_company, COUNTERPARTY_KEY AS counterparty_key,
                    NOT_BY_POLICY AS not_by_policy, NOT_BY_POLICY_SUM AS not_by_policy_sum, CANCELLED AS cancelled
             FROM base_insurance_visits WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        Database::pdo()->prepare(
            'INSERT INTO base_insurance_visits
                (DT, ID_CLIENT, ID_BRANCH, SUMM, PAY_COMPANY, COUNTERPARTY_KEY, NOT_BY_POLICY, NOT_BY_POLICY_SUM, CANCELLED)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $data['dt'], $data['id_client'], $data['id_branch'], $data['summ'], $data['pay_company'],
            $data['counterparty_key'], $data['not_by_policy'], $data['not_by_policy_sum'], $data['cancelled'],
        ]);

        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        Database::pdo()->prepare(
            'UPDATE base_insurance_visits SET DT=?, ID_CLIENT=?, ID_BRANCH=?, SUMM=?, PAY_COMPANY=?,
                    COUNTERPARTY_KEY=?, NOT_BY_POLICY=?, NOT_BY_POLICY_SUM=?, CANCELLED=? WHERE ID=?'
        )->execute([
            $data['dt'], $data['id_client'], $data['id_branch'], $data['summ'], $data['pay_company'],
            $data['counterparty_key'], $data['not_by_policy'], $data['not_by_policy_sum'], $data['cancelled'], $id,
        ]);
    }

    /** @param list<int> $ids */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
        if ($ids === [] || !Database::tableExists('base_insurance_visits')) {
            return 0;
        }
        $in = implode(',', $ids);
        Database::pdo()->exec("DELETE FROM base_insurance_visits WHERE ID IN ($in)");

        return count($ids);
    }
}
