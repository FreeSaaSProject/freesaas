<?php
declare(strict_types=1);

final class AccountMoveTypesRepository
{
    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'tree' => '__tree__',
            'id' => 'ID',
            'name' => 'NAME',
            'pid' => 'PID',
            'num' => 'NUM',
            'enabled' => 'ENABLED',
        ];
    }

    /**
     * @param array{q?:string,order?:string,limit?:int,offset?:int} $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_account_move_types')) {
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
        $sqlWhere = implode(' AND ', $where);
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_account_move_types WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();
        $order = trim((string)($opts['order'] ?? '')) ?: '__tree__';
        $tree = $order === '__tree__' || stripos($order, '__tree__') !== false;
        $limit = max(0, (int)($opts['limit'] ?? 100));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $fotCol = Database::columnExists('base_account_move_types', 'FOT_KIND')
            ? ', FOT_KIND AS fot_kind'
            : ', 0 AS fot_kind';
        $sql = 'SELECT ID AS id, NAME AS name, DESCR AS descr, DT AS dt, PID AS pid,
                       ENABLED AS enabled, ID_ACCOUNT AS account_id, NUM AS num,
                       DIRECTION AS direction, ID_TYPE AS odds_type,
                       ID_PAYMENT_ENABLED AS payment_enabled' . $fotCol . ',
                       ID_USER_PAYMENT_ENABLED AS user_payment_enabled,
                       ID_SUPPLIER_ENABLED AS supplier_enabled,
                       ID_MOVEMENT_LINKED_ENABLED AS linked_enabled,
                       ID_FUND_ENABLED AS fund_enabled,
                       EXCLUDE_PL AS exclude_pl
                FROM base_account_move_types WHERE ' . $sqlWhere;
        if (!$tree) {
            $sql .= ' ORDER BY ' . $order;
            if ($limit > 0) {
                $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
            }
        } else {
            $sql .= ' ORDER BY NUM ASC, NAME ASC, ID ASC';
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $byId = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $r['odds_type'] = (int)$r['odds_type'];
            $r['fund_enabled'] = (int)$r['fund_enabled'];
            $r['depth'] = 0;
            $byId[(int)$r['id']] = $r;
        }
        $items = array_values(self::extendMeta($byId));
        if ($tree) {
            $items = self::orderAsTree($items);
            if ($limit > 0) {
                $items = array_slice($items, $offset, $limit);
            }
        }
        $ids = [];
        foreach ($items as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        $counts = self::moveCountsByTypeIds($ids);
        foreach ($items as &$row) {
            $id = (int)($row['id'] ?? 0);
            $row['moves_count'] = (int)($counts[$id] ?? 0);
        }
        unset($row);
        return ['items' => $items, 'total' => $total];
    }

    /**
     * @param list<int> $ids
     * @return array<int,int> type_id => non-deleted moves count
     */
    public static function moveCountsByTypeIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_account_moves')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $deleted = Database::columnExists('base_account_moves', 'DELETED') ? ' AND DELETED = 0' : '';
        $st = Database::pdo()->prepare(
            "SELECT ID_TYPE AS type_id, COUNT(*) AS cnt
             FROM base_account_moves
             WHERE ID_TYPE IN ($ph)$deleted
             GROUP BY ID_TYPE"
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int)$r['type_id']] = (int)$r['cnt'];
        }
        return $out;
    }

    public static function setEnabled(int $id, bool $enabled): bool
    {
        if ($id < 1 || !Database::tableExists('base_account_move_types')) {
            return false;
        }
        $st = Database::pdo()->prepare('UPDATE base_account_move_types SET ENABLED = ? WHERE ID = ?');
        $st->execute([$enabled ? 1 : 0, $id]);
        return $st->rowCount() > 0;
    }

    /**
     * Depth-first nest: parents then children (siblings by NUM, NAME, ID).
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public static function orderAsTree(array $items): array
    {
        $byPid = [];
        $ids = [];
        foreach ($items as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $ids[$id] = true;
            $pid = (int)($row['pid'] ?? 0);
            $byPid[$pid][] = $row;
        }
        foreach ($byPid as &$siblings) {
            usort($siblings, static function (array $a, array $b): int {
                $c = ((int)($a['num'] ?? 0)) <=> ((int)($b['num'] ?? 0));
                if ($c !== 0) {
                    return $c;
                }
                $c = strcmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
                if ($c !== 0) {
                    return $c;
                }
                return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
            });
        }
        unset($siblings);

        $out = [];
        $seen = [];
        $walk = static function (int $pid, int $depth) use (&$walk, &$byPid, &$out, &$seen): void {
            foreach ($byPid[$pid] ?? [] as $row) {
                $id = (int)$row['id'];
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $row['depth'] = $depth;
                $out[] = $row;
                $walk($id, $depth + 1);
            }
        };
        $walk(0, 0);
        // Orphans / cycles: parent missing from set, or unreachable from roots.
        foreach ($items as $row) {
            $id = (int)($row['id'] ?? 0);
            if ($id < 1 || isset($seen[$id])) {
                continue;
            }
            $row['depth'] = 0;
            $seen[$id] = true;
            $out[] = $row;
            $walk($id, 1);
        }
        return $out;
    }

    /** @return array<int,string> */
    public static function names(bool $enabledOnly = false): array
    {
        if (!Database::tableExists('base_account_move_types')) {
            return [];
        }
        $sql = 'SELECT ID, NAME, PID FROM base_account_move_types';
        if ($enabledOnly) {
            $sql .= ' WHERE ENABLED > 0';
        }
        $sql .= ' ORDER BY PID ASC, NUM ASC, NAME ASC';
        $out = [];
        foreach (Database::pdo()->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $prefix = ((int)$r['PID'] > 0) ? '— ' : '';
            $out[(int)$r['ID']] = $prefix . (string)$r['NAME'];
        }
        return $out;
    }

    /** Leaf types suitable for posting (enabled, typically with direction). */
    /** @return array<int,string> */
    public static function leafNames(): array
    {
        $meta = self::leafMeta();
        $out = [];
        foreach ($meta as $id => $row) {
            $out[$id] = (string)$row['name'];
        }
        return $out;
    }

    /**
     * Enabled types with form flags for progressive create/edit UI.
     *
     * @return array<int, array{
     *   name:string, account_id:int, direction:int,
     *   payment_enabled:int, fot_kind:int, user_payment_enabled:int,
     *   supplier_enabled:int, fund_enabled:int, linked_enabled:int,
     *   act_in_enabled:int
     * }>
     */
    public static function leafMeta(): array
    {
        if (!Database::tableExists('base_account_move_types')) {
            return [];
        }
        $fotCol = Database::columnExists('base_account_move_types', 'FOT_KIND')
            ? ', FOT_KIND AS fot_kind'
            : ', 0 AS fot_kind';
        $out = [];
        $rows = Database::pdo()->query(
            'SELECT ID AS id, NAME AS name, PID AS pid, ID_ACCOUNT AS account_id, DIRECTION AS direction,
                    ID_TYPE AS odds_type,
                    ID_PAYMENT_ENABLED AS payment_enabled' . $fotCol . ',
                    ID_USER_PAYMENT_ENABLED AS user_payment_enabled,
                    ID_SUPPLIER_ENABLED AS supplier_enabled,
                    ID_FUND_ENABLED AS fund_enabled,
                    ID_MOVEMENT_LINKED_ENABLED AS linked_enabled,
                    ID_ACT_IN_ENABLED AS act_in_enabled
             FROM base_account_move_types
             WHERE ENABLED > 0
             ORDER BY PID ASC, NUM ASC, NAME ASC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $out[$id] = [
                'name' => (string)$r['name'],
                'pid' => (int)$r['pid'],
                'account_id' => (int)$r['account_id'],
                'direction' => (int)$r['direction'],
                'odds_type' => (int)$r['odds_type'],
                'payment_enabled' => (int)$r['payment_enabled'],
                'fot_kind' => (int)($r['fot_kind'] ?? 0),
                'user_payment_enabled' => (int)$r['user_payment_enabled'],
                'supplier_enabled' => (int)$r['supplier_enabled'],
                'fund_enabled' => (int)$r['fund_enabled'],
                'linked_enabled' => (int)$r['linked_enabled'],
                'act_in_enabled' => (int)$r['act_in_enabled'],
            ];
        }
        return self::extendMeta($out);
    }

    /**
     * Ordinary cash-flow / P&L article: child type, direction +1 or -1, not a paired transfer.
     *
     * @param array<string,mixed>|null $type
     */
    public static function isReportLeaf(?array $type): bool
    {
        if ($type === null) {
            return false;
        }
        if (!empty($type['linked_enabled'])) {
            return false;
        }
        $pid = (int)($type['pid'] ?? 0);
        $dir = (int)($type['direction'] ?? 0);
        return $pid > 0 && ($dir === 1 || $dir === -1);
    }

    /**
     * Enabled report leaves for ordinary move posting. Does not replace leafMeta().
     *
     * @return array<int, array<string,mixed>>
     */
    public static function postingMeta(): array
    {
        $out = [];
        foreach (self::leafMeta() as $id => $row) {
            if (self::isReportLeaf($row)) {
                $out[(int)$id] = $row;
            }
        }
        return $out;
    }

    /** @return array<int,string> */
    public static function postingNames(): array
    {
        $out = [];
        foreach (self::postingMeta() as $id => $row) {
            $out[(int)$id] = (string)$row['name'];
        }
        return $out;
    }

    /**
     * First enabled report leaf, optionally limited to one cash direction.
     * Used by checks that must not post onto a root folder.
     */
    public static function firstReportLeafId(int $direction = 0): int
    {
        foreach (self::postingMeta() as $id => $row) {
            if ($direction !== 0 && (int)($row['direction'] ?? 0) !== $direction) {
                continue;
            }
            return (int)$id;
        }
        return 0;
    }

    /**
     * @param array<string,mixed>|null $type
     */
    public static function assertOrdinaryPosting(?array $type): void
    {
        if ($type === null) {
            throw new InvalidArgumentException(t('ledger.moves.err.type'));
        }
        if (!empty($type['linked_enabled'])) {
            throw new InvalidArgumentException(t('ledger.moves.err.use_transfer_form'));
        }
        if (!self::isReportLeaf($type)) {
            throw new InvalidArgumentException(t('ledger.moves.err.type_not_report'));
        }
    }

    /**
     * Lets enabled modules add derived keys to type metadata (EventBus ledger.types.meta).
     *
     * @param array<int,array<string,mixed>> $meta
     * @return array<int,array<string,mixed>>
     */
    public static function extendMeta(array $meta): array
    {
        if ($meta === []) {
            return $meta;
        }
        $payload = EventBus::emit('ledger.types.meta', ['meta' => $meta]);
        $out = is_array($payload['meta'] ?? null) ? $payload['meta'] : $meta;
        foreach ($meta as $id => $row) {
            if (!isset($out[$id]) || !is_array($out[$id])) {
                $out[$id] = $row;
            }
        }
        return $out;
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_account_move_types')) {
            return null;
        }
        $fotCol = Database::columnExists('base_account_move_types', 'FOT_KIND')
            ? ', FOT_KIND AS fot_kind'
            : ', 0 AS fot_kind';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name, DESCR AS descr, DT AS dt, PID AS pid,
                    ENABLED AS enabled, ID_ACCOUNT AS account_id, NUM AS num,
                    DIRECTION AS direction, ID_TYPE AS odds_type,
                    ID_ACT_IN_ENABLED AS act_in_enabled,
                    ID_PAYMENT_ENABLED AS payment_enabled' . $fotCol . ',
                    ID_USER_PAYMENT_ENABLED AS user_payment_enabled,
                    ID_SUPPLIER_ENABLED AS supplier_enabled,
                    ID_INCASS_ENABLED AS incass_enabled,
                    ID_MOVEMENT_LINKED_ENABLED AS linked_enabled,
                    ID_FUND_ENABLED AS fund_enabled,
                    IS_VARIABLE AS is_variable, EXCLUDE_PL AS exclude_pl,
                    IS_USNO_DISCOUNTING AS usno_discounting, IS_USNO_PAYING AS usno_paying,
                    IS_DIV AS is_div'
            . (Database::columnExists('base_account_move_types', 'IS_EQUITY_CAP')
                ? ', IS_EQUITY_CAP AS is_equity_cap'
                : ', 0 AS is_equity_cap')
            . (Database::columnExists('base_account_move_types', 'IS_ASSET_SALE')
                ? ', IS_ASSET_SALE AS is_asset_sale'
                : ', 0 AS is_asset_sale')
            . (Database::columnExists('base_account_move_types', 'IS_PAYROLL_BURDEN')
                ? ', IS_PAYROLL_BURDEN AS is_payroll_burden'
                : ', 0 AS is_payroll_burden')
            . (Database::columnExists('base_account_move_types', 'ID_PROCEDURE_TYPE')
                ? ', ID_PROCEDURE_TYPE AS procedure_type_id'
                : ', 0 AS procedure_type_id')
            . '
             FROM base_account_move_types WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['fot_kind'] = (int)($row['fot_kind'] ?? 0);
        $row['is_payroll_burden'] = (int)($row['is_payroll_burden'] ?? 0);
        $row['procedure_type_id'] = (int)($row['procedure_type_id'] ?? 0);
        $row['odds_type'] = (int)($row['odds_type'] ?? 0);
        $row['fund_enabled'] = (int)($row['fund_enabled'] ?? 0);
        $row['is_equity_cap'] = (int)($row['is_equity_cap'] ?? 0);
        $row['is_asset_sale'] = (int)($row['is_asset_sale'] ?? 0);
        $ext = self::extendMeta([$id => $row]);
        return $ext[$id] ?? $row;
    }

    public static function findByName(string $name): ?array
    {
        $name = trim($name);
        if ($name === '' || !Database::tableExists('base_account_move_types')) {
            return null;
        }
        $fotCol = Database::columnExists('base_account_move_types', 'FOT_KIND')
            ? ', FOT_KIND AS fot_kind'
            : ', 0 AS fot_kind';
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name, ID_ACCOUNT AS account_id, DIRECTION AS direction,
                    ID_PAYMENT_ENABLED AS payment_enabled' . $fotCol . '
             FROM base_account_move_types WHERE NAME = ? AND ENABLED > 0 LIMIT 1'
        );
        $st->execute([$name]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['fot_kind'] = (int)($row['fot_kind'] ?? 0);
        return $row;
    }

    /**
     * Enabled move type marked as FOT for payments ACCOUNT (1=bank, 2=cash).
     *
     * @return array<string,mixed>|null
     */
    public static function findFotByPaymentAccount(int $account): ?array
    {
        $kind = $account === 2 ? 2 : ($account === 1 ? 1 : 0);
        if ($kind < 1 || !Database::tableExists('base_account_move_types')
            || !Database::columnExists('base_account_move_types', 'FOT_KIND')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, NAME AS name, ID_ACCOUNT AS account_id, DIRECTION AS direction,
                    ID_PAYMENT_ENABLED AS payment_enabled, FOT_KIND AS fot_kind
             FROM base_account_move_types
             WHERE FOT_KIND = ? AND ENABLED > 0
             ORDER BY ID ASC
             LIMIT 1'
        );
        $st->execute([$kind]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $row['fot_kind'] = (int)$row['fot_kind'];
        return $row;
    }

    /** @param array<string,mixed> $post @return array<string,mixed> */
    public static function dataFromPost(array $post): array
    {
        $name = trim((string)($post['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException(t('ledger.types.err.name'));
        }
        $direction = (int)($post['direction'] ?? 0);
        if (!in_array($direction, [-1, 0, 1], true)) {
            $direction = 0;
        }
        $pid = max(0, (int)($post['pid'] ?? 0));
        $linked = !empty($post['linked_enabled']);
        // A child that is not a transfer type is a working article: reports ignore direction 0.
        if ($pid > 0 && !$linked && !in_array($direction, [-1, 1], true)) {
            throw new InvalidArgumentException(t('ledger.types.err.direction_leaf'));
        }
        $odds = (int)($post['odds_type'] ?? 1);
        if (!in_array($odds, [1, 2, 3], true)) {
            $odds = 1;
        }
        return [
            'name' => $name,
            'descr' => trim((string)($post['descr'] ?? '')),
            'pid' => $pid,
            'enabled' => !empty($post['enabled']) ? 1 : 0,
            'account_id' => max(0, (int)($post['account_id'] ?? 0)),
            'num' => (int)($post['num'] ?? 0),
            'direction' => $direction,
            'odds_type' => $odds,
            'payment_enabled' => !empty($post['payment_enabled']) ? 1 : 0,
            'fot_kind' => self::normalizeFotKind((int)($post['fot_kind'] ?? 0)),
            'user_payment_enabled' => !empty($post['user_payment_enabled']) ? 1 : 0,
            'supplier_enabled' => !empty($post['supplier_enabled']) ? 1 : 0,
            'linked_enabled' => !empty($post['linked_enabled']) ? 1 : 0,
            'fund_enabled' => !empty($post['fund_enabled']) ? 1 : 0,
            'act_in_enabled' => !empty($post['act_in_enabled']) ? 1 : 0,
            'exclude_pl' => !empty($post['exclude_pl']) ? 1 : 0,
            'usno_discounting' => !empty($post['usno_discounting']) ? 1 : 0,
            'usno_paying' => !empty($post['usno_paying']) ? 1 : 0,
            'is_div' => !empty($post['is_div']) ? 1 : 0,
            'is_equity_cap' => !empty($post['is_equity_cap']) ? 1 : 0,
            'is_asset_sale' => !empty($post['is_asset_sale']) ? 1 : 0,
            'is_payroll_burden' => !empty($post['is_payroll_burden']) ? 1 : 0,
            'procedure_type_id' => max(0, (int)($post['procedure_type_id'] ?? 0)),
            'dt' => time(),
        ];
    }

    public static function normalizeFotKind(int $kind): int
    {
        return in_array($kind, [0, 1, 2], true) ? $kind : 0;
    }

    public static function fotKindLabel(int $kind): string
    {
        $key = 'ledger.types.fot_kind.' . self::normalizeFotKind($kind);
        $label = t($key);
        return $label !== $key ? $label : (string)$kind;
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $cols = [
            'NAME', 'DESCR', 'DT', 'PID', 'ENABLED', 'ID_ACCOUNT', 'NUM', 'DIRECTION', 'ID_TYPE',
            'ID_PAYMENT_ENABLED', 'ID_USER_PAYMENT_ENABLED', 'ID_SUPPLIER_ENABLED',
            'ID_MOVEMENT_LINKED_ENABLED', 'ID_FUND_ENABLED', 'ID_ACT_IN_ENABLED', 'EXCLUDE_PL',
        ];
        $params = [
            $data['name'], $data['descr'], $data['dt'], $data['pid'], $data['enabled'],
            $data['account_id'], $data['num'], $data['direction'], $data['odds_type'],
            $data['payment_enabled'], $data['user_payment_enabled'], $data['supplier_enabled'],
            $data['linked_enabled'], $data['fund_enabled'], $data['act_in_enabled'], $data['exclude_pl'],
        ];
        // FOT_KIND is additive; the rest are legacy oper NOT NULL columns without DEFAULT (strict SQL mode).
        $optional = [
            'FOT_KIND' => self::normalizeFotKind((int)($data['fot_kind'] ?? 0)),
            'ID_INCASS_ENABLED' => 0,
            'IS_VARIABLE' => 0,
            'IS_USNO_DISCOUNTING' => !empty($data['usno_discounting']) ? 1 : 0,
            'IS_USNO_PAYING' => !empty($data['usno_paying']) ? 1 : 0,
            'IS_DIV' => !empty($data['is_div']) ? 1 : 0,
            'IS_EQUITY_CAP' => !empty($data['is_equity_cap']) ? 1 : 0,
            'IS_ASSET_SALE' => !empty($data['is_asset_sale']) ? 1 : 0,
            'IS_PAYROLL_BURDEN' => !empty($data['is_payroll_burden']) ? 1 : 0,
            'ID_PROCEDURE_TYPE' => max(0, (int)($data['procedure_type_id'] ?? 0)),
        ];
        foreach ($optional as $col => $val) {
            if (Database::columnExists('base_account_move_types', $col)) {
                $cols[] = $col;
                $params[] = $val;
            }
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_account_move_types (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')'
        );
        $st->execute($params);
        return (int)Database::pdo()->lastInsertId();
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $sets = [
            'NAME = ?', 'DESCR = ?', 'PID = ?', 'ENABLED = ?', 'ID_ACCOUNT = ?', 'NUM = ?',
            'DIRECTION = ?', 'ID_TYPE = ?',
            'ID_PAYMENT_ENABLED = ?', 'ID_USER_PAYMENT_ENABLED = ?', 'ID_SUPPLIER_ENABLED = ?',
            'ID_MOVEMENT_LINKED_ENABLED = ?', 'ID_FUND_ENABLED = ?', 'ID_ACT_IN_ENABLED = ?', 'EXCLUDE_PL = ?',
        ];
        $params = [
            $data['name'], $data['descr'], $data['pid'], $data['enabled'], $data['account_id'],
            $data['num'], $data['direction'], $data['odds_type'],
            $data['payment_enabled'], $data['user_payment_enabled'], $data['supplier_enabled'],
            $data['linked_enabled'], $data['fund_enabled'], $data['act_in_enabled'], $data['exclude_pl'],
        ];
        if (Database::columnExists('base_account_move_types', 'FOT_KIND')) {
            $sets[] = 'FOT_KIND = ?';
            $params[] = self::normalizeFotKind((int)($data['fot_kind'] ?? 0));
        }
        foreach ([
            'IS_USNO_DISCOUNTING' => !empty($data['usno_discounting']) ? 1 : 0,
            'IS_USNO_PAYING' => !empty($data['usno_paying']) ? 1 : 0,
            'IS_DIV' => !empty($data['is_div']) ? 1 : 0,
            'IS_EQUITY_CAP' => !empty($data['is_equity_cap']) ? 1 : 0,
            'IS_ASSET_SALE' => !empty($data['is_asset_sale']) ? 1 : 0,
            'IS_PAYROLL_BURDEN' => !empty($data['is_payroll_burden']) ? 1 : 0,
            'ID_PROCEDURE_TYPE' => max(0, (int)($data['procedure_type_id'] ?? 0)),
        ] as $col => $val) {
            if (Database::columnExists('base_account_move_types', $col)) {
                $sets[] = $col . ' = ?';
                $params[] = $val;
            }
        }
        $params[] = $id;
        $st = Database::pdo()->prepare(
            'UPDATE base_account_move_types SET ' . implode(', ', $sets) . ' WHERE ID = ?'
        );
        $st->execute($params);
    }

    /**
     * Push type default P&L direction onto all non-deleted DPS of this type.
     * procedure_type_id=0 clears direction on those moves.
     */
    public static function applyProcedureTypeToMoves(int $typeId, int $procedureTypeId): int
    {
        if (
            $typeId < 1
            || !Database::tableExists('base_account_moves')
            || !Database::columnExists('base_account_moves', 'ID_PROCEDURE_TYPE')
        ) {
            return 0;
        }
        $procedureTypeId = max(0, $procedureTypeId);
        $uid = class_exists('Auth', false) ? (Auth::userId() ?: 0) : 0;
        $now = time();
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves
             SET ID_PROCEDURE_TYPE = ?, ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID_TYPE = ? AND DELETED = 0 AND ID_MOVEMENT_LINKED = 0
               AND ID_PROCEDURE_TYPE <> ?'
        );
        $st->execute([$procedureTypeId, $uid, $now, $typeId, $procedureTypeId]);
        return $st->rowCount();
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
        $st = Database::pdo()->prepare("DELETE FROM base_account_move_types WHERE ID IN ($ph)");
        $st->execute($ids);
        return $st->rowCount();
    }

    public static function oddsLabel(int $odds): string
    {
        $key = 'ledger.types.odds.' . $odds;
        $label = t($key);
        return $label !== $key ? $label : (string)$odds;
    }
}
