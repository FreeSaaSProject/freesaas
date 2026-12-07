<?php
declare(strict_types=1);

final class LedgerAccountsRepository
{
    private static function hasBranchCol(): bool
    {
        return class_exists('BranchesSchema', false) && BranchesSchema::hasBranchColumn('base_accounts');
    }

    private static function anyBranchAssigned(): bool
    {
        if (!self::hasBranchCol() || !Database::tableExists('base_accounts')) {
            return false;
        }
        return (int)Database::pdo()->query('SELECT COUNT(*) FROM base_accounts WHERE ID_BRANCH > 0')->fetchColumn() > 0;
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'ID',
            'name' => 'NAME',
            'enabled' => 'ENABLED',
            'type' => 'ID_TYPE',
        ];
    }

    /**
     * @param array{q?:string,branch_id?:int|null,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_accounts')) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(NAME LIKE ? OR DESCR LIKE ? OR CAST(ID AS CHAR) = ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
            $params[] = $q;
        }
        $hasBranch = self::hasBranchCol();
        if ($hasBranch && class_exists('BranchContext', false) && BranchContext::isActive()) {
            $reqBranch = array_key_exists('branch_id', $opts) && $opts['branch_id'] !== null
                ? (int)$opts['branch_id']
                : null;
            $incZero = !self::anyBranchAssigned();
            $bf = BranchContext::sqlFilter('ID_BRANCH', $reqBranch, $incZero);
            if ($bf['sql'] !== '') {
                $where[] = $bf['sql'];
                foreach ($bf['params'] as $bp) {
                    $params[] = $bp;
                }
            }
        }
        if (class_exists('LedgerAccountAcl', false)) {
            $allowed = LedgerAccountAcl::allowedAccountIds();
            if ($allowed !== null) {
                if ($allowed === []) {
                    $where[] = '0=1';
                } else {
                    $ph = implode(',', array_fill(0, count($allowed), '?'));
                    $where[] = "ID IN ($ph)";
                    foreach ($allowed as $aid) {
                        $params[] = $aid;
                    }
                }
            }
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_accounts WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();
        $order = trim((string)($opts['order'] ?? '')) ?: 'NAME ASC';
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $branchCol = $hasBranch ? ', ID_BRANCH AS id_branch' : ', 0 AS id_branch';
        $sql = "SELECT ID AS id, NAME AS name, DESCR AS descr, DT AS dt,
                       ENABLED AS enabled, ID_TYPE AS id_type$branchCol
                FROM base_accounts WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    /** @return array<int,string> */
    public static function names(bool $enabledOnly = false, bool $includeSharedForTransfer = false): array
    {
        if (!Database::tableExists('base_accounts')) {
            return [];
        }
        $where = ['1=1'];
        $params = [];
        if ($enabledOnly) {
            $where[] = 'ENABLED > 0';
        }
        if (self::hasBranchCol() && class_exists('BranchContext', false) && BranchContext::isActive()) {
            $incZero = $includeSharedForTransfer || !self::anyBranchAssigned();
            $bf = BranchContext::sqlFilter('ID_BRANCH', null, $incZero);
            if ($bf['sql'] !== '') {
                $where[] = $bf['sql'];
                $params = $bf['params'];
            }
        }
        if (class_exists('LedgerAccountAcl', false)) {
            $allowed = LedgerAccountAcl::allowedAccountIds();
            if ($allowed !== null) {
                if ($allowed === []) {
                    $where[] = '0=1';
                } else {
                    $ph = implode(',', array_fill(0, count($allowed), '?'));
                    $where[] = "ID IN ($ph)";
                    foreach ($allowed as $aid) {
                        $params[] = $aid;
                    }
                }
            }
        }
        $st = Database::pdo()->prepare('SELECT ID, NAME FROM base_accounts WHERE ' . implode(' AND ', $where) . ' ORDER BY NAME ASC');
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int)$r['ID']] = (string)$r['NAME'];
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_accounts')) {
            return null;
        }
        $branchCol = self::hasBranchCol() ? ', ID_BRANCH AS id_branch' : ', 0 AS id_branch';
        $st = Database::pdo()->prepare(
            "SELECT ID AS id, NAME AS name, DESCR AS descr, DT AS dt,
                    ENABLED AS enabled, ID_TYPE AS id_type$branchCol
             FROM base_accounts WHERE ID = ? LIMIT 1"
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** @param array<string,mixed> $post @return array<string,mixed> */
    public static function dataFromPost(array $post): array
    {
        $name = trim((string)($post['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException(t('ledger.accounts.err.name'));
        }
        if (mb_strlen($name) > 20) {
            $name = mb_substr($name, 0, 20);
        }
        $idType = (int)($post['id_type'] ?? 2);
        if (!in_array($idType, [1, 2], true)) {
            $idType = 2;
        }
        $idBranch = 0;
        if (self::hasBranchCol()) {
            $idBranch = array_key_exists('id_branch', $post)
                ? max(0, (int)$post['id_branch'])
                : ((class_exists('BranchContext', false) && BranchContext::isActive()) ? BranchContext::defaultForWrite(true) : 0);
            if ($idBranch > 0 && class_exists('BranchContext', false) && BranchContext::isActive()) {
                BranchContext::assertBranchAccess($idBranch);
            }
        }
        return [
            'name' => $name,
            'descr' => trim((string)($post['descr'] ?? '')),
            'enabled' => !empty($post['enabled']) ? 1 : 0,
            'id_type' => $idType,
            'id_branch' => $idBranch,
            'dt' => time(),
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        if (self::hasBranchCol()) {
            $st = Database::pdo()->prepare(
                'INSERT INTO base_accounts (NAME, DESCR, DT, ENABLED, ID_TYPE, ID_BRANCH) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $st->execute([
                $data['name'],
                $data['descr'],
                $data['dt'],
                $data['enabled'],
                $data['id_type'],
                (int)($data['id_branch'] ?? 0),
            ]);
            return (int)Database::pdo()->lastInsertId();
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_accounts (NAME, DESCR, DT, ENABLED, ID_TYPE) VALUES (?, ?, ?, ?, ?)'
        );
        $st->execute([$data['name'], $data['descr'], $data['dt'], $data['enabled'], $data['id_type']]);
        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        if (self::hasBranchCol() && array_key_exists('id_branch', $data)) {
            $st = Database::pdo()->prepare(
                'UPDATE base_accounts SET NAME = ?, DESCR = ?, ENABLED = ?, ID_TYPE = ?, ID_BRANCH = ? WHERE ID = ?'
            );
            $st->execute([$data['name'], $data['descr'], $data['enabled'], $data['id_type'], (int)$data['id_branch'], $id]);
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_accounts SET NAME = ?, DESCR = ?, ENABLED = ?, ID_TYPE = ? WHERE ID = ?'
        );
        $st->execute([$data['name'], $data['descr'], $data['enabled'], $data['id_type'], $id]);
    }

    /** @param list<int> $ids @return int */
    public static function deleteByIds(array $ids): int
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === []) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare("DELETE FROM base_accounts WHERE ID IN ($ph)");
        $st->execute($ids);
        return $st->rowCount();
    }

    public static function typeLabel(int $type): string
    {
        $key = 'ledger.accounts.type.' . $type;
        $label = t($key);
        return $label !== $key ? $label : (string)$type;
    }
}
