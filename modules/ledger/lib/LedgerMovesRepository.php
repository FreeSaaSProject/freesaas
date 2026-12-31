<?php
declare(strict_types=1);

final class LedgerMovesRepository
{
    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return [
            'id' => 'm.ID',
            'dt' => 'm.DT',
            'dt_create' => 'm.DT_CREATE',
            'dt_update' => 'm.DT_UPDATE',
            'account' => 'm.ID_ACCOUNT',
            'type' => 'm.ID_TYPE',
            'sum' => 'm.SUMM',
        ];
    }

    /**
     * Oper applyPrevAccountMoveDefaults: last 5 moves of this type → unanimous default or top-2 buttons.
     *
     * @return array{
     *   defaults: array{direction?:int,account_id?:int,supplier_id?:int},
     *   buttons: array{direction?:list<array{val:string,cnt:int,total:int,label:string}>,account_id?:list<array{val:string,cnt:int,total:int,label:string}>,supplier_id?:list<array{val:string,cnt:int,total:int,label:string}>}
     * }
     */
    public static function prevSuggestionsForType(int $typeId): array
    {
        $out = ['defaults' => [], 'buttons' => []];
        if ($typeId < 1 || !Database::tableExists('base_account_moves')) {
            return $out;
        }
        $aclSql = '';
        $aclParams = [];
        if (class_exists('LedgerAccountAcl', false)) {
            $acl = LedgerAccountAcl::sqlFilter('ID_ACCOUNT');
            if ($acl !== null) {
                $aclSql = ' AND ' . $acl['sql'];
                $aclParams = $acl['params'];
            }
        }
        $st = Database::pdo()->prepare(
            'SELECT DIRECTION AS direction, ID_ACCOUNT AS account_id, ID_SUPPLIER AS supplier_id
             FROM base_account_moves
             WHERE ID_TYPE = ? AND DELETED = 0' . $aclSql . '
             ORDER BY DT DESC, ID DESC
             LIMIT 5'
        );
        $st->execute(array_merge([$typeId], $aclParams));
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            $st = Database::pdo()->prepare(
                'SELECT DIRECTION AS direction, ID_ACCOUNT AS account_id, ID_SUPPLIER AS supplier_id
                 FROM base_account_moves
                 WHERE ID_TYPE = ?' . $aclSql . '
                 ORDER BY DT DESC, ID DESC
                 LIMIT 5'
            );
            $st->execute(array_merge([$typeId], $aclParams));
            $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        if ($rows === []) {
            return $out;
        }
        $accounts = LedgerAccountsRepository::names(false);
        $suppliers = class_exists('SuppliersRepository') ? SuppliersRepository::names(false) : [];
        foreach (['direction', 'account_id', 'supplier_id'] as $field) {
            $values = [];
            foreach ($rows as $row) {
                $v = (int)$row[$field];
                // Move form only allows credit/debit — skip "no change" (0).
                if ($field === 'direction' && !in_array($v, [-1, 1], true)) {
                    continue;
                }
                $values[] = (string)$v;
            }
            $variants = self::prevTopVariants($values, 2);
            if ($variants === []) {
                continue;
            }
            $unanimous = count($variants) === 1 && (int)$variants[0]['cnt'] === count($values);
            if ($unanimous) {
                $out['defaults'][$field] = (int)$variants[0]['val'];
                continue;
            }
            $btns = [];
            foreach ($variants as $v) {
                $btns[] = [
                    'val' => (string)$v['val'],
                    'cnt' => (int)$v['cnt'],
                    'total' => (int)$v['total'],
                    'label' => self::prevValueLabel($field, (string)$v['val'], $accounts, $suppliers),
                ];
            }
            $out['buttons'][$field] = $btns;
        }
        return $out;
    }

    /**
     * Past moves with same type + account + amount → top suppliers by frequency.
     *
     * @return list<array{id:int,name:string,cnt:int,total:int}>
     */
    public static function suggestSuppliers(
        int $typeId,
        int $accountId,
        float $summ,
        int $excludeId = 0,
        int $limit = 3
    ): array {
        if ($typeId < 1 || $accountId < 1 || $summ <= 0.0 || !Database::tableExists('base_account_moves')) {
            return [];
        }
        $summ = round($summ, 2);
        $limit = max(1, min(10, $limit));
        $st = Database::pdo()->prepare(
            'SELECT ID_SUPPLIER AS supplier_id, COUNT(*) AS cnt
             FROM base_account_moves
             WHERE ID_TYPE = ? AND ID_ACCOUNT = ? AND DELETED = 0
               AND ID_SUPPLIER > 0
               AND ROUND(SUMM, 2) = ?
               AND ID <> ?
             GROUP BY ID_SUPPLIER
             ORDER BY cnt DESC, MAX(DT) DESC, MAX(ID) DESC
             LIMIT ' . $limit
        );
        $st->execute([$typeId, $accountId, $summ, max(0, $excludeId)]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return [];
        }
        $stTot = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_account_moves
             WHERE ID_TYPE = ? AND ID_ACCOUNT = ? AND DELETED = 0
               AND ID_SUPPLIER > 0
               AND ROUND(SUMM, 2) = ?
               AND ID <> ?'
        );
        $stTot->execute([$typeId, $accountId, $summ, max(0, $excludeId)]);
        $total = (int)$stTot->fetchColumn();
        $names = class_exists('SuppliersRepository') ? SuppliersRepository::names(false) : [];
        $out = [];
        foreach ($rows as $r) {
            $sid = (int)$r['supplier_id'];
            if ($sid < 1) {
                continue;
            }
            $out[] = [
                'id' => $sid,
                'name' => $names[$sid] ?? (t('ledger.moves.field.supplier') . ' #' . $sid),
                'cnt' => (int)$r['cnt'],
                'total' => $total,
            ];
        }
        return $out;
    }

    /**
     * Batch fingerprint suggestions for list rows (keyed by move id).
     *
     * @param list<array{id:int,type_id:int,account_id:int,summ?:float|int|string}> $items
     * @return array<int, list<array{id:int,name:string,cnt:int,total:int}>>
     */
    public static function suggestSuppliersForMoves(array $items, int $limit = 3): array
    {
        $cache = [];
        $out = [];
        foreach ($items as $it) {
            $mid = (int)($it['id'] ?? 0);
            if ($mid < 1) {
                continue;
            }
            $typeId = (int)($it['type_id'] ?? 0);
            $accountId = (int)($it['account_id'] ?? 0);
            $summ = round((float)($it['summ'] ?? 0), 2);
            $key = $typeId . '|' . $accountId . '|' . number_format($summ, 2, '.', '');
            if (!isset($cache[$key])) {
                $cache[$key] = self::suggestSuppliers($typeId, $accountId, $summ, 0, $limit);
            }
            $out[$mid] = $cache[$key];
        }
        return $out;
    }

    /** Set counterparty on a move that requires one (list quick-apply). */
    public static function setSupplierId(int $moveId, int $supplierId): void
    {
        if ($moveId < 1) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $moveId]));
        }
        if ($supplierId < 1) {
            throw new InvalidArgumentException(t('ledger.moves.err.supplier'));
        }
        $row = self::find($moveId);
        if (!$row || (int)($row['deleted'] ?? 0) > 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $moveId]));
        }
        $type = AccountMoveTypesRepository::find((int)$row['type_id']);
        if (!$type || empty($type['supplier_enabled'])) {
            throw new InvalidArgumentException(t('ledger.moves.err.supplier_not_needed'));
        }
        if (class_exists('SuppliersRepository')) {
            $sup = SuppliersRepository::find($supplierId);
            if (!$sup) {
                throw new InvalidArgumentException(t('ledger.moves.err.supplier'));
            }
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves
             SET ID_SUPPLIER = ?, ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID = ? AND DELETED = 0'
        );
        $st->execute([$supplierId, Auth::userId() ?: 0, time(), $moveId]);
    }

    /**
     * @param list<string> $values
     * @return list<array{val:string,cnt:int,total:int}>
     */
    private static function prevTopVariants(array $values, int $limit = 2): array
    {
        $freq = [];
        $firstSeen = [];
        foreach ($values as $i => $v) {
            $v = (string)$v;
            if (!isset($freq[$v])) {
                $freq[$v] = 0;
                $firstSeen[$v] = $i;
            }
            $freq[$v]++;
        }
        $items = [];
        foreach ($freq as $k => $c) {
            $items[] = ['val' => $k, 'cnt' => $c, 'seen' => $firstSeen[$k]];
        }
        usort($items, static function (array $a, array $b): int {
            if ($a['cnt'] !== $b['cnt']) {
                return $b['cnt'] <=> $a['cnt'];
            }
            return $a['seen'] <=> $b['seen'];
        });
        $total = count($values);
        $out = [];
        foreach (array_slice($items, 0, max(1, $limit)) as $it) {
            $out[] = ['val' => (string)$it['val'], 'cnt' => (int)$it['cnt'], 'total' => $total];
        }
        return $out;
    }

    /** @param array<int,string> $accounts @param array<int,string> $suppliers */
    private static function prevValueLabel(string $field, string $val, array $accounts, array $suppliers): string
    {
        if ($field === 'direction') {
            if ($val === '-1') {
                return t('ledger.dir.label.out');
            }
            if ($val === '1') {
                return t('ledger.dir.label.in');
            }
            return t('ledger.dir.label.none');
        }
        if ($field === 'account_id') {
            $id = (int)$val;
            return $accounts[$id] ?? (t('ledger.moves.col.account') . ' #' . $id);
        }
        if ($field === 'supplier_id') {
            $id = (int)$val;
            if ($id < 1) {
                return t('ledger.moves.supplier_none');
            }
            return $suppliers[$id] ?? (t('ledger.moves.field.supplier') . ' #' . $id);
        }
        return $val;
    }

    public static function accountBalance(int $accountId): float
    {
        if ($accountId < 1 || !Database::tableExists('base_account_moves')) {
            return 0.0;
        }
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(DIRECTION * SUMM), 0) FROM base_account_moves
             WHERE ID_ACCOUNT = ? AND DELETED = 0'
        );
        $st->execute([$accountId]);
        return (float)$st->fetchColumn();
    }

    /**
     * Balances by account. When $onOrBeforeDt is set, only moves with DT <= that instant.
     *
     * @return array<int,float>
     */
    public static function balancesByAccount(?int $onOrBeforeDt = null): array
    {
        if (!Database::tableExists('base_account_moves')) {
            return [];
        }
        $sql = 'SELECT ID_ACCOUNT AS account_id, COALESCE(SUM(DIRECTION * SUMM), 0) AS bal
                FROM base_account_moves WHERE DELETED = 0';
        $params = [];
        if ($onOrBeforeDt !== null) {
            $sql .= ' AND DT <= ?';
            $params[] = max(0, $onOrBeforeDt);
        }
        if (class_exists('LedgerAccountAcl', false)) {
            $acl = LedgerAccountAcl::sqlFilter('ID_ACCOUNT');
            if ($acl !== null) {
                $sql .= ' AND ' . $acl['sql'];
                array_push($params, ...$acl['params']);
            }
        }
        $sql .= ' GROUP BY ID_ACCOUNT';
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $out[(int)$row['account_id']] = (float)$row['bal'];
        }
        return $out;
    }

    /**
     * Account ids that have at least one non-deleted move with DT >= $sinceDt.
     *
     * @return array<int,true>
     */
    public static function accountIdsWithMovesSince(int $sinceDt): array
    {
        if (!Database::tableExists('base_account_moves')) {
            return [];
        }
        $sql = 'SELECT DISTINCT ID_ACCOUNT AS account_id FROM base_account_moves
             WHERE DELETED = 0 AND DT >= ?';
        $params = [max(0, $sinceDt)];
        if (class_exists('LedgerAccountAcl', false)) {
            $acl = LedgerAccountAcl::sqlFilter('ID_ACCOUNT');
            if ($acl !== null) {
                $sql .= ' AND ' . $acl['sql'];
                array_push($params, ...$acl['params']);
            }
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $aid = (int)$row['account_id'];
            if ($aid > 0) {
                $out[$aid] = true;
            }
        }
        return $out;
    }

    /**
     * Newest move id for current list filters (DT DESC, ID DESC).
     *
     * @param array{q?:string,account_id?:int,type_id?:int,year?:int,month?:int,payment_id?:int,supplier_id?:int} $opts
     */
    public static function newestMoveId(array $opts = []): ?int
    {
        return self::newestMoveIdOnOrBefore($opts, null);
    }

    /**
     * Newest move with DT <= $onOrBeforeDt (recon attachment target). Null $onOrBeforeDt = any date.
     *
     * @param array{q?:string,account_id?:int,type_id?:int,year?:int,month?:int,payment_id?:int,supplier_id?:int} $opts
     */
    public static function newestMoveIdOnOrBefore(array $opts, ?int $onOrBeforeDt): ?int
    {
        if (!Database::tableExists('base_account_moves')) {
            return null;
        }
        $built = self::buildListWhere($opts);
        $where = $built['where'];
        $params = $built['params'];
        if ($onOrBeforeDt !== null) {
            $where .= ' AND m.DT <= ?';
            $params[] = $onOrBeforeDt;
        }
        $st = Database::pdo()->prepare(
            "SELECT m.ID FROM base_account_moves m WHERE $where ORDER BY m.DT DESC, m.ID DESC LIMIT 1"
        );
        $st->execute($params);
        $id = $st->fetchColumn();
        return $id !== false ? (int)$id : null;
    }

    /**
     * Running balance after each move (oper totalSummsArray), same filters as list, ASC by DT.
     *
     * @param array{q?:string,account_id?:int,type_id?:int,year?:int,month?:int,payment_id?:int,supplier_id?:int} $opts
     * @return array<int,float> move id => balance after that move
     */
    public static function runningBalances(array $opts = []): array
    {
        if (!Database::tableExists('base_account_moves')) {
            return [];
        }
        $built = self::buildListWhere($opts);
        $sql = 'SELECT m.ID AS id, m.DIRECTION AS direction, m.SUMM AS summ
                FROM base_account_moves m
                WHERE ' . $built['where'] . ' ORDER BY m.DT ASC, m.ID ASC';
        $st = Database::pdo()->prepare($sql);
        $st->execute($built['params']);
        $running = 0.0;
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $running = round($running + ((int)$row['direction'] * (float)$row['summ']), 2);
            $out[(int)$row['id']] = $running;
        }
        return $out;
    }

    /**
     * @param array{q?:string,account_id?:int,type_id?:int,type_ids?:string|list<int>,direction?:int,date_from?:string,date_to?:string,year?:int,month?:int,payment_id?:int,supplier_id?:int,include_deleted?:bool} $opts
     * @return array{where:string,params:list<mixed>}
     */
    private static function buildListWhere(array $opts): array
    {
        $where = ['1=1'];
        $params = [];
        if (empty($opts['include_deleted'])) {
            $where[] = 'm.DELETED = 0';
        }
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(m.DESCR LIKE ? OR CAST(m.ID AS CHAR) = ?)';
            $params[] = '%' . $q . '%';
            $params[] = $q;
        }
        $accountId = (int)($opts['account_id'] ?? 0);
        if ($accountId > 0) {
            $where[] = 'm.ID_ACCOUNT = ?';
            $params[] = $accountId;
        }
        if (class_exists('LedgerAccountAcl', false)) {
            $acl = LedgerAccountAcl::sqlFilter('m.ID_ACCOUNT');
            if ($acl !== null) {
                $where[] = $acl['sql'];
                array_push($params, ...$acl['params']);
            }
        }
        if (Database::tableExists('base_accounts')
            && class_exists('BranchesSchema', false)
            && BranchesSchema::hasBranchColumn('base_accounts')
            && class_exists('BranchContext', false)
            && BranchContext::isActive()
        ) {
            $anyAssigned = (int)Database::pdo()->query('SELECT COUNT(*) FROM base_accounts WHERE ID_BRANCH > 0')->fetchColumn() > 0;
            $reqBranch = array_key_exists('branch_id', $opts) && $opts['branch_id'] !== null
                ? (int)$opts['branch_id']
                : null;
            $bf = BranchContext::sqlFilter('a_br.ID_BRANCH', $reqBranch, !$anyAssigned);
            if ($bf['sql'] !== '') {
                $where[] = 'EXISTS (SELECT 1 FROM base_accounts a_br WHERE a_br.ID = m.ID_ACCOUNT AND ' . $bf['sql'] . ')';
                array_push($params, ...$bf['params']);
            }
        }
        $typeId = (int)($opts['type_id'] ?? 0);
        if ($typeId > 0) {
            $where[] = 'm.ID_TYPE = ?';
            $params[] = $typeId;
        }
        // Several types at once (a group of cost articles): «5,7,9» or a list of ids.
        $typeIds = $opts['type_ids'] ?? [];
        if (is_string($typeIds)) {
            $typeIds = explode(',', $typeIds);
        }
        $typeIds = array_values(array_unique(array_filter(array_map('intval', (array)$typeIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($typeIds !== []) {
            $where[] = 'm.ID_TYPE IN (' . implode(',', array_fill(0, count($typeIds), '?')) . ')';
            array_push($params, ...$typeIds);
        }
        // Income (1) or expense (-1) only.
        $direction = (int)($opts['direction'] ?? 0);
        if ($direction !== 0) {
            $where[] = 'm.DIRECTION = ?';
            $params[] = $direction > 0 ? 1 : -1;
        }
        // Dates are inclusive, local midnight to 23:59:59 (YYYY-MM-DD).
        $dateFrom = (string)($opts['date_from'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $where[] = 'm.DT >= ?';
            $params[] = (int)strtotime($dateFrom . ' 00:00:00');
        }
        $dateTo = (string)($opts['date_to'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $where[] = 'm.DT <= ?';
            $params[] = (int)strtotime($dateTo . ' 23:59:59');
        }
        $year = (int)($opts['year'] ?? 0);
        $month = (int)($opts['month'] ?? 0);
        if ($year > 0 && $month > 0) {
            $start = mktime(0, 0, 0, $month, 1, $year) ?: 0;
            $end = mktime(23, 59, 59, $month, (int)date('t', $start), $year) ?: 0;
            $where[] = 'm.DT >= ? AND m.DT <= ?';
            $params[] = $start;
            $params[] = $end;
        } elseif ($year > 0) {
            $start = mktime(0, 0, 0, 1, 1, $year) ?: 0;
            $end = mktime(23, 59, 59, 12, 31, $year) ?: 0;
            $where[] = 'm.DT >= ? AND m.DT <= ?';
            $params[] = $start;
            $params[] = $end;
        }
        $paymentId = (int)($opts['payment_id'] ?? 0);
        if ($paymentId > 0) {
            $where[] = 'm.ID_PAYMENT = ?';
            $params[] = $paymentId;
        }
        $supplierId = (int)($opts['supplier_id'] ?? 0);
        if ($supplierId > 0) {
            $where[] = 'm.ID_SUPPLIER = ?';
            $params[] = $supplierId;
        }
        // 1 = promised not paid, 2 = promised paid, 3 = overdue not paid (oper PROMISE_EXECUTED filter)
        $promise = (int)($opts['promise'] ?? 0);
        if ($promise === 1) {
            $where[] = 'm.DT_PROMISED > 0 AND m.PROMISE_EXECUTED = 0';
        } elseif ($promise === 2) {
            $where[] = 'm.DT_PROMISED > 0 AND m.PROMISE_EXECUTED > 0';
        } elseif ($promise === 3) {
            $where[] = 'm.DT_PROMISED > 0 AND m.DT_PROMISED < ? AND m.PROMISE_EXECUTED = 0';
            $params[] = time();
        }
        // 1 = unconfirmed, 2 = confirmed (oper confirm filter)
        $unconfirmed = (int)($opts['unconfirmed'] ?? 0);
        if ($unconfirmed === 1) {
            $where[] = 'm.UNCONFIRMED > 0';
        } elseif ($unconfirmed === 2) {
            $where[] = 'm.UNCONFIRMED = 0';
        }
        // Inbox: 1=all, 2=no supplier, 3=FOT uncovered (not acknowledged).
        $bankReview = (int)($opts['bank_review'] ?? 0);
        if (in_array($bankReview, [1, 2, 3], true)) {
            $need = self::needsReviewWhere('m', $bankReview);
            $where[] = '(' . $need['sql'] . ')';
            foreach ($need['params'] as $p) {
                $params[] = $p;
            }
        }
        if (!empty($opts['is_split']) && Database::columnExists('base_account_moves', 'IS_SPLIT')) {
            $where[] = 'm.IS_SPLIT = 1';
        }
        if (!empty($opts['accrual']) && Database::columnExists('base_account_moves', 'ACCRUAL_MONTHS')) {
            $where[] = 'm.ACCRUAL_MONTHS > 1';
        }
        $hooked = EventBus::emit('ledger.moves.list.where', [
            'opts' => $opts,
            'where' => $where,
            'params' => $params,
        ]);
        if (is_array($hooked)) {
            $where = is_array($hooked['where'] ?? null) ? $hooked['where'] : $where;
            $params = is_array($hooked['params'] ?? null) ? $hooked['params'] : $params;
        }
        return ['where' => implode(' AND ', $where), 'params' => $params];
    }

    /**
     * Bank-inbox predicates.
     * $kind: 1=all, 2=missing supplier only, 3=FOT sum mismatch (not FOT_ALLOC_ACK).
     *
     * @return array{sql:string,params:list<mixed>}
     */
    public static function needsReviewWhere(string $alias = 'm', int $kind = 1): array
    {
        $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias) ?: 'm';
        $kind = in_array($kind, [1, 2, 3], true) ? $kind : 1;
        $parts = [];
        $params = [];

        if ($kind === 1) {
            $hasMap = Database::tableExists('base_bank_tx_map');
            $defaultType = 0;
            if ($hasMap
                && ModuleManager::isEnabled('banks')
                && class_exists('BanksConfig', false)) {
                $defaultType = BanksConfig::defaultMoveTypeId();
            }
            if ($hasMap && $defaultType > 0) {
                $parts[] = "EXISTS (SELECT 1 FROM base_bank_tx_map t WHERE t.ID_MOVE = {$a}.ID)
                    AND {$a}.ID_TYPE = ?";
                $params[] = $defaultType;
            }
        }

        if ($kind === 1 || $kind === 2) {
            if (Database::tableExists('base_account_move_types')) {
                $parts[] = "EXISTS (
                        SELECT 1 FROM base_account_move_types ty
                        WHERE ty.ID = {$a}.ID_TYPE AND ty.ID_SUPPLIER_ENABLED > 0
                    ) AND IFNULL({$a}.ID_SUPPLIER, 0) = 0";
            }
        }

        if ($kind === 1 || $kind === 3) {
            $fotSql = self::fotMismatchSql($a);
            if ($fotSql !== '') {
                $parts[] = $fotSql;
            }
        }

        if ($parts === []) {
            return ['sql' => '0=1', 'params' => []];
        }
        return ['sql' => '(' . implode(') OR (', $parts) . ')', 'params' => $params];
    }

    /** FOT type + linked sum ≠ move sum + not acknowledged. Empty string if schema missing. */
    private static function fotMismatchSql(string $alias): string
    {
        if (!Database::tableExists('base_account_move_types')
            || !Database::columnExists('base_account_move_types', 'FOT_KIND')
            || !Database::tableExists('base_payment_move_links')) {
            return '';
        }
        $ack = Database::columnExists('base_account_moves', 'FOT_ALLOC_ACK')
            ? " AND IFNULL({$alias}.FOT_ALLOC_ACK, 0) = 0"
            : '';
        return "EXISTS (
                SELECT 1 FROM base_account_move_types ty
                WHERE ty.ID = {$alias}.ID_TYPE AND ty.FOT_KIND > 0
            ) AND ABS(
                ROUND(ABS({$alias}.SUMM), 2)
                - ROUND(COALESCE((
                    SELECT SUM(l.SUMM) FROM base_payment_move_links l WHERE l.ID_MOVE = {$alias}.ID
                ), 0), 2)
            ) > 0.009{$ack}";
    }

    /** Count of moves matching {@see needsReviewWhere()} for $kind (1|2|3). */
    public static function countNeedsReview(int $kind = 1): int
    {
        if (!Database::tableExists('base_account_moves')) {
            return 0;
        }
        $built = self::needsReviewWhere('m', $kind);
        if ($built['sql'] === '0=1') {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_account_moves m WHERE m.DELETED = 0 AND (' . $built['sql'] . ')'
        );
        $st->execute($built['params']);
        return (int)$st->fetchColumn();
    }

    /**
     * Accept (or clear) FOT allocation mismatch without changing DPS / settlement sums.
     */
    public static function setFotAllocAck(int $moveId, bool $acked): void
    {
        if ($moveId < 1 || !Database::tableExists('base_account_moves')) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $moveId]));
        }
        if (!Database::columnExists('base_account_moves', 'FOT_ALLOC_ACK')) {
            throw new RuntimeException(t('payments.alloc.err.ack_schema'));
        }
        $row = self::find($moveId);
        if ($row === null || (int)($row['deleted'] ?? 0) > 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $moveId]));
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves
             SET FOT_ALLOC_ACK = ?, ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID = ? AND DELETED = 0'
        );
        $st->execute([$acked ? 1 : 0, Auth::userId(), time(), $moveId]);
    }

    /**
     * Bulk accept FOT mismatches (skip non-FOT / already covered / already acked).
     *
     * @param list<int> $ids
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function setFotAllocAckByIds(array $ids, bool $acked = true): array
    {
        $ids = self::sanitizeIds($ids);
        $done = 0;
        $skipped = [];
        if ($ids === []) {
            return ['done' => 0, 'skipped' => []];
        }
        if (!Database::columnExists('base_account_moves', 'FOT_ALLOC_ACK')) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('payments.alloc.err.ack_schema')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        $linked = [];
        if (class_exists('PaymentMoveLinksRepository', false) && PaymentMoveLinksRepository::ready()) {
            $linked = PaymentMoveLinksRepository::linkedSumsByMoveIds($ids);
        }
        foreach ($ids as $id) {
            $row = self::find($id);
            if ($row === null || (int)($row['deleted'] ?? 0) > 0) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.not_found', ['id' => $id])];
                continue;
            }
            $type = AccountMoveTypesRepository::find((int)$row['type_id']);
            if (!self::isFotType($type)) {
                $skipped[] = ['id' => $id, 'reason' => t('payments.alloc.err.not_fot')];
                continue;
            }
            $moveSum = abs((float)($row['summ'] ?? 0));
            $linkedSum = (float)($linked[$id] ?? 0.0);
            $mismatch = class_exists('PaymentMoveLinksRepository', false)
                && PaymentMoveLinksRepository::isAllocMismatch($moveSum, $linkedSum);
            if ($acked) {
                if (!$mismatch) {
                    $skipped[] = ['id' => $id, 'reason' => t('payments.alloc.err.no_mismatch')];
                    continue;
                }
                if (!empty($row['fot_alloc_ack'])) {
                    $skipped[] = ['id' => $id, 'reason' => t('payments.alloc.err.already_acked')];
                    continue;
                }
            } elseif (empty($row['fot_alloc_ack'])) {
                $skipped[] = ['id' => $id, 'reason' => t('payments.alloc.err.not_acked')];
                continue;
            }
            try {
                self::setFotAllocAck($id, $acked);
                $done++;
            } catch (Throwable $e) {
                $skipped[] = ['id' => $id, 'reason' => $e->getMessage()];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /** Overdue promised payments (for home notices). */
    public static function countOverduePromises(): int
    {
        if (!Database::tableExists('base_account_moves')) {
            return 0;
        }
        $st = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM base_account_moves
             WHERE DELETED = 0 AND DT_PROMISED > 0 AND DT_PROMISED < ? AND PROMISE_EXECUTED = 0'
        );
        $st->execute([time()]);
        return (int)$st->fetchColumn();
    }

    /**
     * @param array{
     *   q?:string,account_id?:int,type_id?:int,year?:int,month?:int,
     *   payment_id?:int,supplier_id?:int,include_deleted?:bool,
     *   order?:string,limit?:int,offset?:int
     * } $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_account_moves')) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $built = self::buildListWhere($opts);
        $sqlWhere = $built['where'];
        $params = $built['params'];
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_account_moves m WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();

        $order = trim((string)($opts['order'] ?? '')) ?: 'm.DT DESC, m.ID DESC';
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sourceCol = Database::columnExists('base_account_moves', 'ID_SOURCE')
            ? ', m.ID_SOURCE AS source_id'
            : ', 0 AS source_id';
        $fotAckCol = Database::columnExists('base_account_moves', 'FOT_ALLOC_ACK')
            ? ', m.FOT_ALLOC_ACK AS fot_alloc_ack'
            : ', 0 AS fot_alloc_ack';
        $sql = "SELECT m.ID AS id, m.ID_ACCOUNT AS account_id, m.ID_TYPE AS type_id,
                       m.DIRECTION AS direction, m.SUMM AS summ, m.DESCR AS descr,
                       m.DT AS dt, m.DT_CREATE AS dt_create, m.ID_USER_CREATE AS user_create,
                       m.UNCONFIRMED AS unconfirmed, m.DELETED AS deleted,
                       m.ID_PAYMENT AS payment_id, m.ID_SUPPLIER AS supplier_id,
                       m.ID_USER_PAYMENT AS user_payment, m.ID_MOVEMENT_LINKED AS linked_id,
                       m.ID_ACCOUNT_TO AS account_to, m.ID_FUND_MOVEMENT AS fund_movement_id,
                       m.ID_USER_UPDATE AS user_update, m.DT_UPDATE AS dt_update,
                       m.ID_ACT2_IN AS act2_in, m.ACT2_NOT_REQ AS act2_not_req,
                       m.DT_PROMISED AS dt_promised, m.PROMISE_EXECUTED AS promise_executed
                       $sourceCol $fotAckCol
                FROM base_account_moves m
                WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $items = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $items[] = self::castRow($row);
        }
        return ['items' => $items, 'total' => $total];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_account_moves')) {
            return null;
        }
        $sourceCol = Database::columnExists('base_account_moves', 'ID_SOURCE')
            ? ', ID_SOURCE AS source_id'
            : ', 0 AS source_id';
        $fotAckCol = Database::columnExists('base_account_moves', 'FOT_ALLOC_ACK')
            ? ', FOT_ALLOC_ACK AS fot_alloc_ack'
            : ', 0 AS fot_alloc_ack';
        $rm01 = '';
        foreach (
            [
                'IS_SPLIT' => 'is_split',
                'IS_REFUND' => 'is_refund',
                'REFUND_OF_MOVE_ID' => 'refund_of_move_id',
                'ID_PROCEDURE_TYPE' => 'procedure_type_id',
                'DT_LINKED_RECEIVE' => 'dt_linked_receive',
                'DT_ACCRUAL_START' => 'dt_accrual_start',
                'DT_ACCRUAL_END' => 'dt_accrual_end',
                'ACCRUAL_MONTHS' => 'accrual_months',
            ] as $col => $alias
        ) {
            $rm01 .= Database::columnExists('base_account_moves', $col)
                ? ', ' . $col . ' AS ' . $alias
                : ', 0 AS ' . $alias;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_ACCOUNT AS account_id, ID_TYPE AS type_id,
                    DIRECTION AS direction, SUMM AS summ, DESCR AS descr,
                    DT AS dt, DT_CREATE AS dt_create, ID_USER_CREATE AS user_create,
                    UNCONFIRMED AS unconfirmed, DELETED AS deleted,
                    ID_PAYMENT AS payment_id, ID_SUPPLIER AS supplier_id,
                    ID_USER_PAYMENT AS user_payment, ID_MOVEMENT_LINKED AS linked_id,
                    ID_ACCOUNT_TO AS account_to, ID_FUND_MOVEMENT AS fund_movement_id,
                    ID_USER_UPDATE AS user_update, DT_UPDATE AS dt_update,
                    ID_ACT2_IN AS act2_in, ACT2_NOT_REQ AS act2_not_req,
                    DT_PROMISED AS dt_promised, PROMISE_EXECUTED AS promise_executed
                    ' . $sourceCol . $fotAckCol . $rm01 . '
             FROM base_account_moves WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $cast = self::castRow($row);
        $cast['splits'] = AccountMoveSplitsRepository::listForMove($id);
        return $cast;
    }

    public static function hasMoveForPayment(int $paymentId): bool
    {
        if ($paymentId < 1) {
            return false;
        }
        // Multi-allocation table owned by payments (base_*); ignore links to soft-deleted DPS.
        if (Database::tableExists('base_payment_move_links')
            && Database::tableExists('base_account_moves')) {
            $st = Database::pdo()->prepare(
                'SELECT 1 FROM base_payment_move_links l
                 INNER JOIN base_account_moves m ON m.ID = l.ID_MOVE AND m.DELETED = 0
                 WHERE l.ID_PAYMENT = ? LIMIT 1'
            );
            $st->execute([$paymentId]);
            if ((bool)$st->fetchColumn()) {
                return true;
            }
        } elseif (Database::tableExists('base_payment_move_links')) {
            $st = Database::pdo()->prepare(
                'SELECT 1 FROM base_payment_move_links WHERE ID_PAYMENT = ? LIMIT 1'
            );
            $st->execute([$paymentId]);
            if ((bool)$st->fetchColumn()) {
                return true;
            }
        }
        if (!Database::tableExists('base_account_moves')) {
            return false;
        }
        $st = Database::pdo()->prepare(
            'SELECT 1 FROM base_account_moves WHERE ID_PAYMENT = ? AND DELETED = 0 LIMIT 1'
        );
        $st->execute([$paymentId]);
        return (bool)$st->fetchColumn();
    }

    /**
     * Linked ledger move IDs for one payment (non-deleted).
     *
     * @return list<int>
     */
    public static function moveIdsForPayment(int $paymentId): array
    {
        $map = self::moveIdsByPaymentIds([$paymentId]);
        return $map[$paymentId] ?? [];
    }

    /**
     * @param list<int> $paymentIds
     * @return array<int, list<int>> payment_id => move ids (asc)
     */
    public static function moveIdsByPaymentIds(array $paymentIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $paymentIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_account_moves')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "SELECT ID, ID_PAYMENT FROM base_account_moves
             WHERE ID_PAYMENT IN ($ph) AND DELETED = 0
             ORDER BY ID ASC"
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $pid = (int)$row['ID_PAYMENT'];
            $out[$pid][] = (int)$row['ID'];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    public static function dataFromPost(array $post, ?array $existing = null): array
    {
        $accountId = (int)($post['account_id'] ?? 0);
        $typeId = (int)($post['type_id'] ?? 0);
        if ($accountId < 1) {
            throw new InvalidArgumentException(t('ledger.moves.err.account'));
        }
        if ($typeId < 1) {
            throw new InvalidArgumentException(t('ledger.moves.err.type'));
        }
        $type = AccountMoveTypesRepository::find($typeId);
        if (!$type) {
            throw new InvalidArgumentException(t('ledger.moves.err.type'));
        }
        $keepLegacyType = $existing !== null && (int)($existing['type_id'] ?? 0) === $typeId;
        if (!$keepLegacyType) {
            AccountMoveTypesRepository::assertOrdinaryPosting($type);
        } elseif (!empty($type['linked_enabled']) && self::isTransferMove($existing)) {
            throw new InvalidArgumentException(t('ledger.moves.err.use_transfer_form'));
        }
        $sum = money_parse((string)($post['summ'] ?? '0'));
        if ($sum <= 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.sum'));
        }
        $dt = self::parseDt((string)($post['dt'] ?? ''));
        if ($dt < 1) {
            $dt = time();
        }
        $directionRaw = $post['direction'] ?? '';
        if ($directionRaw === '' || $directionRaw === null) {
            throw new InvalidArgumentException(t('ledger.moves.err.direction'));
        }
        $direction = (int)$directionRaw;
        if (!in_array($direction, [-1, 1], true)) {
            throw new InvalidArgumentException(t('ledger.moves.err.direction'));
        }

        $paymentId = !empty($type['payment_enabled']) ? max(0, (int)($post['payment_id'] ?? 0)) : 0;
        $userPayment = !empty($type['user_payment_enabled']) ? max(0, (int)($post['user_payment'] ?? 0)) : 0;
        $supplierId = !empty($type['supplier_enabled']) ? max(0, (int)($post['supplier_id'] ?? 0)) : 0;
        if (!empty($type['supplier_enabled']) && $supplierId < 1) {
            throw new InvalidArgumentException(t('ledger.moves.err.supplier'));
        }
        // External reference owned by another module; validated via ledger.moves.validate.
        $fundMovementId = array_key_exists('fund_movement_id', $post)
            ? max(0, (int)$post['fund_movement_id'])
            : (int)($existing['fund_movement_id'] ?? 0);
        $sourceId = 0;
        if (Database::columnExists('base_account_moves', 'ID_SOURCE')) {
            $sourceId = array_key_exists('source_id', $post)
                ? max(0, (int)$post['source_id'])
                : (int)($existing['source_id'] ?? 0);
        }
        $act2In = 0;
        $act2NotReq = 0;
        if (!empty($type['act_in_enabled']) && ModuleManager::isEnabled('stickers')) {
            $act2In = max(0, (int)($post['act2_in'] ?? 0));
            $act2NotReq = !empty($post['act2_not_req']) ? 1 : 0;
        }

        $dtPromised = self::parsePromisedDt((string)($post['dt_promised'] ?? ''));
        if ($dtPromised > 0) {
            $accDay = self::dayStart($dt);
            $promDay = self::dayStart($dtPromised);
            if ($promDay < $accDay) {
                throw new InvalidArgumentException(t('ledger.moves.err.promised_before_dt'));
            }
        }
        $promiseExecuted = 0;
        if ($dtPromised > 0 && $dtPromised <= time()) {
            $promiseExecuted = !empty($post['promise_executed']) ? 1 : 0;
        }

        $splitsOn = LedgerSettings::splitsEnabled();
        $splitsProvided = $splitsOn && (array_key_exists('splits', $post) || !empty($post['split_editor']));
        $splits = [];
        if ($splitsProvided) {
            $splitsRaw = $post['splits'] ?? [];
            if (is_string($splitsRaw) && $splitsRaw !== '') {
                $decoded = json_decode($splitsRaw, true);
                $splitsRaw = is_array($decoded) ? $decoded : [];
            }
            if (!is_array($splitsRaw)) {
                $splitsRaw = [];
            }
            $splits = AccountMoveSplitsRepository::normalizeList($splitsRaw);
            if (count($splits) === 1) {
                // Single line is not a split — fold into parent type.
                $typeId = (int)$splits[0]['type_id'];
                $type = AccountMoveTypesRepository::find($typeId) ?: $type;
                $splits = [];
            }
            if ($splits !== []) {
                $typeId = (int)$splits[0]['type_id'];
                $type = AccountMoveTypesRepository::find($typeId) ?: $type;
            }
        }
        $finalTypeId = (int)($type['id'] ?? $typeId);
        $typeUnchanged = $existing !== null && (int)($existing['type_id'] ?? 0) === $finalTypeId;
        if (!$typeUnchanged) {
            AccountMoveTypesRepository::assertOrdinaryPosting(is_array($type) ? $type : null);
        }
        if ($splits !== []) {
            self::assertSplitTypes($splits, $existing);
        }

        $isRefund = !empty($post['is_refund']) ? 1 : 0;
        $refundOf = $isRefund ? max(0, (int)($post['refund_of_move_id'] ?? 0)) : 0;
        if ($isRefund && $refundOf > 0) {
            $pair = self::find($refundOf);
            if (!$pair || (int)$pair['deleted'] > 0) {
                throw new InvalidArgumentException(t('ledger.moves.err.refund_pair'));
            }
            if ((int)($existing['id'] ?? 0) > 0 && $refundOf === (int)$existing['id']) {
                throw new InvalidArgumentException(t('ledger.moves.err.refund_self'));
            }
        }
        $procedureTypeId = array_key_exists('procedure_type_id', $post)
            ? max(0, (int)$post['procedure_type_id'])
            : max(0, (int)($existing['procedure_type_id'] ?? 0));
        // New move: inherit type default P&L direction when none chosen (edit keeps explicit 0).
        if (
            $existing === null
            && $procedureTypeId < 1
            && is_array($type)
            && (int)($type['procedure_type_id'] ?? 0) > 0
        ) {
            $procedureTypeId = (int)$type['procedure_type_id'];
        }
        $dtLinkedReceive = 0;
        if (array_key_exists('dt_linked_receive', $post)) {
            $rawLr = trim((string)$post['dt_linked_receive']);
            if ($rawLr !== '') {
                if (ctype_digit($rawLr)) {
                    $dtLinkedReceive = (int)$rawLr;
                } else {
                    $parsedLr = strtotime(str_replace('T', ' ', $rawLr));
                    $dtLinkedReceive = $parsedLr !== false ? $parsedLr : 0;
                }
            }
        } elseif ($existing !== null) {
            $dtLinkedReceive = (int)($existing['dt_linked_receive'] ?? 0);
        }

        $accrualOn = LedgerSettings::accrualEnabled();
        $accrualMonths = 0;
        $dtAccrualStart = 0;
        $dtAccrualEnd = 0;
        if (!$accrualOn) {
            // Hidden form fields must not wipe a stored accrual spread.
            $accrualMonths = (int)($existing['accrual_months'] ?? 0);
            $dtAccrualStart = (int)($existing['dt_accrual_start'] ?? 0);
            $dtAccrualEnd = (int)($existing['dt_accrual_end'] ?? 0);
        } else {
            $accrualMonths = max(0, min(24, (int)($post['accrual_months'] ?? ($existing['accrual_months'] ?? 0))));
            if ($accrualMonths > 1) {
                $startRaw = trim((string)($post['dt_accrual_start'] ?? ''));
                if ($startRaw !== '') {
                    if (ctype_digit($startRaw)) {
                        $dtAccrualStart = (int)$startRaw;
                    } else {
                        $parsedAs = strtotime(str_replace('T', ' ', $startRaw));
                        $dtAccrualStart = $parsedAs !== false ? $parsedAs : 0;
                    }
                }
                if ($dtAccrualStart < 1) {
                    $dtAccrualStart = self::dayStart($dt);
                }
                // Inclusive months: start month + (N-1).
                $dtAccrualEnd = strtotime('+' . ($accrualMonths - 1) . ' months', $dtAccrualStart) ?: $dtAccrualStart;
                $dtAccrualEnd = self::dayStart($dtAccrualEnd);
            } elseif ($existing !== null && !array_key_exists('accrual_months', $post)) {
                $dtAccrualStart = (int)($existing['dt_accrual_start'] ?? 0);
                $dtAccrualEnd = (int)($existing['dt_accrual_end'] ?? 0);
                $accrualMonths = (int)($existing['accrual_months'] ?? 0);
            }
        }

        $data = [
            'account_id' => $accountId,
            'type_id' => $typeId,
            'direction' => $direction,
            'summ' => $sum,
            'descr' => trim((string)($post['descr'] ?? '')),
            'dt' => $dt,
            'dt_create' => $existing ? (int)$existing['dt_create'] : time(),
            'user_create' => $existing ? (int)$existing['user_create'] : Auth::userId(),
            'unconfirmed' => !empty($post['unconfirmed']) ? 1 : 0,
            'payment_id' => $paymentId,
            'supplier_id' => $supplierId,
            'user_payment' => $userPayment,
            'fund_movement_id' => $fundMovementId,
            'source_id' => $sourceId,
            'act2_in' => $act2In,
            'act2_not_req' => $act2NotReq,
            'dt_promised' => $dtPromised,
            'promise_executed' => $promiseExecuted,
            'linked_id' => (int)($existing['linked_id'] ?? 0),
            'account_to' => (int)($existing['account_to'] ?? 0),
            'deleted' => (int)($existing['deleted'] ?? 0),
            'is_refund' => $isRefund,
            'refund_of_move_id' => $refundOf,
            'procedure_type_id' => $procedureTypeId,
            'dt_linked_receive' => $dtLinkedReceive,
            'dt_accrual_start' => $dtAccrualStart,
            'dt_accrual_end' => $dtAccrualEnd,
            'accrual_months' => $accrualMonths,
        ];
        if ($splitsProvided) {
            $data['splits'] = $splits;
            $data['is_split'] = $splits !== [] ? 1 : 0;
        }
        // Split XOR refund: whole-move refund clears/forbids split lines.
        if (!empty($data['is_refund'])) {
            if ($splitsProvided && $splits !== []) {
                throw new InvalidArgumentException(t('ledger.moves.err.split_xor_refund'));
            }
            $data['splits'] = [];
            $data['is_split'] = 0;
        }
        return self::applyValidateHook($data, $type, $post, $existing);
    }

    /** Keys of $data that ledger.moves.validate subscribers may change. */
    private const VALIDATE_WRITABLE = ['fund_movement_id', 'source_id'];

    /**
     * @param array<string,mixed> $data
     * @param array<string,mixed> $type
     * @param array<string,mixed> $post
     * @param array<string,mixed>|null $existing
     * @return array<string,mixed>
     */
    private static function applyValidateHook(array $data, array $type, array $post, ?array $existing): array
    {
        $payload = EventBus::emit('ledger.moves.validate', [
            'data' => $data,
            'type' => $type,
            'post' => $post,
            'move_id' => (int)($existing['id'] ?? 0),
            'existing' => $existing,
            'error' => '',
        ]);
        $err = trim((string)($payload['error'] ?? ''));
        if ($err !== '') {
            throw new InvalidArgumentException($err);
        }
        $changed = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        foreach (self::VALIDATE_WRITABLE as $key) {
            if (array_key_exists($key, $changed)) {
                $data[$key] = max(0, (int)$changed[$key]);
            }
        }
        return $data;
    }

    /** Link (or unlink with 0) an external fund movement reference on one move. */
    public static function setFundMovement(int $moveId, int $fundMovementId): void
    {
        if ($moveId < 1) {
            return;
        }
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves SET ID_FUND_MOVEMENT = ?, ID_USER_UPDATE = ?, DT_UPDATE = ? WHERE ID = ?'
        );
        $st->execute([max(0, $fundMovementId), Auth::userId(), time(), $moveId]);
    }

    /**
     * @param list<int> $moveIds
     * @return array<int,int> move id => fund movement id (only linked moves)
     */
    public static function fundMovementRefs(array $moveIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $moveIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_account_moves')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "SELECT ID, ID_FUND_MOVEMENT FROM base_account_moves WHERE ID IN ($ph) AND ID_FUND_MOVEMENT > 0"
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int)$r['ID']] = (int)$r['ID_FUND_MOVEMENT'];
        }
        return $out;
    }

    /**
     * Non-deleted moves referencing given fund movement ids.
     *
     * @param list<int> $fundMovementIds
     * @return array<int, list<array{id:int,dt:int,summ:float,direction:int,descr:string,account_id:int,type_id:int}>>
     */
    public static function listByFundMovements(array $fundMovementIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $fundMovementIds), static function (int $id): bool {
            return $id > 0;
        })));
        if ($ids === [] || !Database::tableExists('base_account_moves')) {
            return [];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = Database::pdo()->prepare(
            "SELECT ID, ID_FUND_MOVEMENT, DT, SUMM, DIRECTION, DESCR, ID_ACCOUNT, ID_TYPE
             FROM base_account_moves
             WHERE ID_FUND_MOVEMENT IN ($ph) AND DELETED = 0
             ORDER BY DT ASC, ID ASC"
        );
        $st->execute($ids);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(int)$r['ID_FUND_MOVEMENT']][] = [
                'id' => (int)$r['ID'],
                'dt' => (int)$r['DT'],
                'summ' => (float)$r['SUMM'],
                'direction' => (int)$r['DIRECTION'],
                'descr' => (string)$r['DESCR'],
                'account_id' => (int)$r['ID_ACCOUNT'],
                'type_id' => (int)$r['ID_TYPE'],
            ];
        }
        return $out;
    }

    /**
     * Ordinary create must use a report leaf. Paired-transfer legs keep a linked type
     * (the first leg is inserted before the link id exists).
     *
     * @param array<string,mixed> $data
     */
    private static function assertCreateType(array $data): void
    {
        $type = AccountMoveTypesRepository::find((int)($data['type_id'] ?? 0));
        if ($type === null) {
            throw new InvalidArgumentException(t('ledger.moves.err.type'));
        }
        if (empty($type['linked_enabled'])) {
            AccountMoveTypesRepository::assertOrdinaryPosting($type);
        }
        $splits = is_array($data['splits'] ?? null) ? $data['splits'] : [];
        if ($splits !== []) {
            self::assertSplitTypes($splits, null);
        }
    }

    /**
     * @param list<array<string,mixed>> $splits
     * @param array<string,mixed>|null $existing
     */
    private static function assertSplitTypes(array $splits, ?array $existing): void
    {
        $kept = [];
        if ($existing !== null) {
            $kept[(int)($existing['type_id'] ?? 0)] = true;
            foreach (is_array($existing['splits'] ?? null) ? $existing['splits'] : [] as $old) {
                $kept[(int)($old['type_id'] ?? 0)] = true;
            }
        }
        foreach ($splits as $sp) {
            $tid = (int)($sp['type_id'] ?? 0);
            $type = AccountMoveTypesRepository::find($tid);
            if ($type === null) {
                throw new InvalidArgumentException(t('ledger.moves.err.type'));
            }
            if (!empty($kept[$tid]) && !AccountMoveTypesRepository::isReportLeaf($type)) {
                continue;
            }
            AccountMoveTypesRepository::assertOrdinaryPosting($type);
        }
    }

    public static function create(array $data): int
    {
        $accountId = (int)($data['account_id'] ?? 0);
        $dt = (int)($data['dt'] ?? 0);
        self::assertCreateType($data);
        LedgerAccountAcl::assertCanWrite($accountId);
        PeriodLockGuard::assertWritable($accountId, $dt);
        $pdo = Database::pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            $id = self::insertMoveRow($data);
            $splits = is_array($data['splits'] ?? null) ? $data['splits'] : [];
            AccountMoveSplitsRepository::replaceForMove($id, (float)$data['summ'], $splits);
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        LedgerReconciliationsRepository::refreshTodaySystemBalance((int)$data['account_id']);
        EventBus::emit('ledger.moves.saved', ['id' => $id, 'is_new' => true, 'source' => 'create']);
        return $id;
    }

    /** @param array<string,mixed> $data */
    private static function insertMoveRow(array $data): int
    {
        // Legacy oper schemas often have NOT NULL columns without DEFAULT (strict SQL mode).
        // Send explicit zeros / empty strings for columns that exist.
        $cols = [
            'ID_ACCOUNT', 'ID_TYPE', 'ID_ACT_IN', 'DIRECTION', 'SUMM', 'DESCR',
            'DT', 'DT_CREATE', 'ID_USER_CREATE', 'UNCONFIRMED',
            'ID_PAYMENT', 'ID_SUPPLIER', 'ID_USER_PAYMENT', 'ID_FUND_MOVEMENT',
            'ID_ACT2_IN', 'ACT2_NOT_REQ', 'DT_PROMISED', 'PROMISE_EXECUTED',
            'ID_MOVEMENT_LINKED', 'ID_ACCOUNT_TO', 'DELETED',
        ];
        $params = [
            (int)$data['account_id'],
            (int)$data['type_id'],
            0, // ID_ACT_IN
            (int)$data['direction'],
            $data['summ'],
            (string)$data['descr'],
            (int)$data['dt'],
            (int)$data['dt_create'],
            (int)$data['user_create'],
            (int)$data['unconfirmed'],
            (int)$data['payment_id'],
            (int)$data['supplier_id'],
            (int)$data['user_payment'],
            (int)$data['fund_movement_id'],
            (int)($data['act2_in'] ?? 0),
            (int)($data['act2_not_req'] ?? 0),
            (int)($data['dt_promised'] ?? 0),
            (int)($data['promise_executed'] ?? 0),
            (int)$data['linked_id'],
            (int)$data['account_to'],
            0, // DELETED
        ];
        $optionalZero = [
            'ID_INCASS' => (int)($data['incass_id'] ?? 0),
            'UNTAKEN' => (int)($data['untaken'] ?? 0),
            'DT_TAKE' => (int)($data['dt_take'] ?? 0),
            'ID_USER_TAKE' => (int)($data['user_take'] ?? 0),
            'ID_USER_UPDATE' => (int)($data['user_update'] ?? 0),
            'DT_UPDATE' => (int)($data['dt_update'] ?? 0),
            'COUNT_AS_INDIRECT' => (int)($data['count_as_indirect'] ?? 0),
            'AMORT_REQ' => (int)($data['amort_req'] ?? 0),
            'AMORT_MONTHS' => (int)($data['amort_months'] ?? 0),
            'AMORT_DATE_START' => (int)($data['amort_date_start'] ?? 0),
            'AMORT_DATE_END' => (int)($data['amort_date_end'] ?? 0),
            'ID_ACTIVE' => (int)($data['active_id'] ?? 0),
            'IS_VARIABLE' => (int)($data['is_variable'] ?? 0),
            'ID_COMMENT' => (int)($data['comment_id'] ?? 0),
            'ID_SOURCE' => (int)($data['source_id'] ?? 0),
            'IS_SPLIT' => !empty($data['splits']) ? 1 : 0,
            'IS_REFUND' => !empty($data['is_refund']) ? 1 : 0,
            'REFUND_OF_MOVE_ID' => (int)($data['refund_of_move_id'] ?? 0),
            'ID_PROCEDURE_TYPE' => (int)($data['procedure_type_id'] ?? 0),
            'DT_LINKED_RECEIVE' => (int)($data['dt_linked_receive'] ?? 0),
            'DT_ACCRUAL_START' => (int)($data['dt_accrual_start'] ?? 0),
            'DT_ACCRUAL_END' => (int)($data['dt_accrual_end'] ?? 0),
            'ACCRUAL_MONTHS' => (int)($data['accrual_months'] ?? 0),
        ];
        foreach ($optionalZero as $col => $val) {
            if (Database::columnExists('base_account_moves', $col)) {
                $cols[] = $col;
                $params[] = $val;
            }
        }
        $optionalEmpty = [
            'TAKE_DESCR' => (string)($data['take_descr'] ?? ''),
            'TYPES_PROC' => (string)($data['types_proc'] ?? ''),
        ];
        foreach ($optionalEmpty as $col => $val) {
            if (Database::columnExists('base_account_moves', $col)) {
                $cols[] = $col;
                $params[] = $val;
            }
        }
        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $st = Database::pdo()->prepare(
            'INSERT INTO base_account_moves (' . implode(', ', $cols) . ') VALUES (' . $placeholders . ')'
        );
        $st->execute($params);
        return (int)Database::pdo()->lastInsertId();
    }

    /** True when move is one side of a paired transfer. */
    public static function isTransferMove(array $row): bool
    {
        return (int)($row['linked_id'] ?? 0) > 0;
    }

    /**
     * Resolve transfer pair for either side id.
     * @return array{from:array<string,mixed>,to:array<string,mixed>}|null
     */
    public static function findTransferPair(int $id): ?array
    {
        $row = self::find($id);
        if (!$row || (int)($row['deleted'] ?? 0) > 0) {
            return null;
        }
        $linked = (int)($row['linked_id'] ?? 0);
        if ($linked < 1) {
            return null;
        }
        $twin = self::find($linked);
        if (!$twin || (int)($twin['deleted'] ?? 0) > 0) {
            return null;
        }
        // Debit (direction < 0) = списание / from; credit = назначение / to.
        if ((int)$row['direction'] < 0) {
            return ['from' => $row, 'to' => $twin];
        }
        if ((int)$twin['direction'] < 0) {
            return ['from' => $twin, 'to' => $row];
        }
        // Ambiguous legacy pair: smaller id was created as "from" in createTransfer.
        if ((int)$row['id'] <= (int)$twin['id']) {
            return ['from' => $row, 'to' => $twin];
        }
        return ['from' => $twin, 'to' => $row];
    }

    /**
     * Update both sides of a transfer (keeps pairing).
     * accountFrom = debit (списание), accountTo = credit (назначение). Directions always −1 / +1.
     * @return array{from_id:int,to_id:int}
     */
    public static function updateTransfer(
        int $eitherId,
        int $typeId,
        int $accountFrom,
        int $accountTo,
        float $summ,
        int $dt,
        string $descr
    ): array {
        $pair = self::findTransferPair($eitherId);
        if ($pair === null) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $eitherId]));
        }
        if ($accountFrom < 1 || $accountTo < 1) {
            throw new InvalidArgumentException(t('ledger.moves.err.account_to'));
        }
        if ($accountFrom === $accountTo) {
            throw new InvalidArgumentException(t('ledger.moves.err.same_account'));
        }
        if ($summ <= 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.sum'));
        }
        $type = AccountMoveTypesRepository::find($typeId);
        if (!$type || empty($type['linked_enabled'])) {
            throw new InvalidArgumentException(t('ledger.moves.err.type'));
        }
        if ($dt < 1) {
            $dt = time();
        }
        LedgerAccountAcl::assertCanWrite($accountFrom);
        LedgerAccountAcl::assertCanWrite($accountTo);
        PeriodLockGuard::assertTransferWritable($accountFrom, $accountTo, $dt);
        PeriodLockGuard::assertMoveWritable($pair['from'], $accountFrom, $dt);
        PeriodLockGuard::assertMoveWritable($pair['to'], $accountTo, $dt);
        // Ignore type.direction for legs — transfer UI is always debit → credit.
        $dirFrom = -1;
        $dirTo = 1;
        $fromId = (int)$pair['from']['id'];
        $toId = (int)$pair['to']['id'];
        $uid = Auth::userId();
        $now = time();
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            LedgerMoveRevisionsRepository::record($fromId, 'update', $pair['from']);
            LedgerMoveRevisionsRepository::record($toId, 'update', $pair['to']);
            $st = $pdo->prepare(
                'UPDATE base_account_moves SET
                 ID_ACCOUNT = ?, ID_TYPE = ?, DIRECTION = ?, SUMM = ?, DESCR = ?, DT = ?,
                 ID_ACCOUNT_TO = ?, UNCONFIRMED = 0,
                 ID_USER_UPDATE = ?, DT_UPDATE = ?
                 WHERE ID = ? AND DELETED = 0'
            );
            $st->execute([$accountFrom, $typeId, $dirFrom, $summ, $descr, $dt, $accountTo, $uid, $now, $fromId]);
            $st->execute([$accountTo, $typeId, $dirTo, $summ, $descr, $dt, $accountFrom, $uid, $now, $toId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        LedgerReconciliationsRepository::refreshTodaySystemBalance($accountFrom);
        LedgerReconciliationsRepository::refreshTodaySystemBalance($accountTo);
        $oldFrom = (int)$pair['from']['account_id'];
        $oldTo = (int)$pair['to']['account_id'];
        if ($oldFrom !== $accountFrom && $oldFrom > 0) {
            LedgerReconciliationsRepository::refreshTodaySystemBalance($oldFrom);
        }
        if ($oldTo !== $accountTo && $oldTo > 0) {
            LedgerReconciliationsRepository::refreshTodaySystemBalance($oldTo);
        }
        return ['from_id' => $fromId, 'to_id' => $toId];
    }

    /** Append a note to the end of DESCR (keeps existing purpose). */
    public static function appendDescr(int $id, string $note): void
    {
        $note = trim($note);
        if ($id < 1 || $note === '' || !Database::tableExists('base_account_moves')) {
            return;
        }
        $row = self::find($id);
        if ($row === null || (int)($row['deleted'] ?? 0) > 0) {
            return;
        }
        LedgerAccountAcl::assertCanWrite((int)$row['account_id']);
        PeriodLockGuard::assertMoveWritable($row);
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves
             SET DESCR = TRIM(CONCAT(IFNULL(DESCR, \'\'), ?, ?)),
                 ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID = ? AND DELETED = 0'
        );
        $st->execute(["\n", $note, Auth::userId() ?: 0, time(), $id]);
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $before = self::find($id);
        if ($before === null || (int)($before['deleted'] ?? 0) > 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $id]));
        }
        $newTypeId = (int)($data['type_id'] ?? $before['type_id']);
        if ($newTypeId !== (int)($before['type_id'] ?? 0)) {
            AccountMoveTypesRepository::assertOrdinaryPosting(AccountMoveTypesRepository::find($newTypeId));
        }
        $splits = is_array($data['splits'] ?? null) ? $data['splits'] : [];
        if (array_key_exists('splits', $data)) {
            self::assertSplitTypes($splits, $before);
        }
        $newAccount = (int)($data['account_id'] ?? $before['account_id']);
        $newDt = (int)($data['dt'] ?? $before['dt']);
        LedgerAccountAcl::assertCanWrite((int)$before['account_id']);
        LedgerAccountAcl::assertCanWrite($newAccount);
        PeriodLockGuard::assertMoveWritable($before, $newAccount, $newDt);
        $pdo = Database::pdo();
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            LedgerMoveRevisionsRepository::record($id, 'update', $before);
            $st = $pdo->prepare(
                'UPDATE base_account_moves SET
                 ID_ACCOUNT = ?, ID_TYPE = ?, DIRECTION = ?, SUMM = ?, DESCR = ?, DT = ?,
                 UNCONFIRMED = ?, ID_PAYMENT = ?, ID_SUPPLIER = ?, ID_USER_PAYMENT = ?,
                 ID_FUND_MOVEMENT = ?, ID_ACT2_IN = ?, ACT2_NOT_REQ = ?,
                 DT_PROMISED = ?, PROMISE_EXECUTED = ?,
                 ID_USER_UPDATE = ?, DT_UPDATE = ?
                 WHERE ID = ? AND DELETED = 0'
            );
            $st->execute([
                $data['account_id'], $data['type_id'], $data['direction'], $data['summ'],
                $data['descr'], $data['dt'], $data['unconfirmed'], $data['payment_id'],
                $data['supplier_id'], $data['user_payment'], $data['fund_movement_id'],
                (int)($data['act2_in'] ?? 0), (int)($data['act2_not_req'] ?? 0),
                (int)($data['dt_promised'] ?? 0), (int)($data['promise_executed'] ?? 0),
                Auth::userId(), time(), $id,
            ]);
            if (Database::columnExists('base_account_moves', 'ID_SOURCE')) {
                $stSrc = $pdo->prepare(
                    'UPDATE base_account_moves SET ID_SOURCE = ? WHERE ID = ? AND DELETED = 0'
                );
                $stSrc->execute([(int)($data['source_id'] ?? 0), $id]);
            }
            self::persistRm01Flags($id, $data);
            // Only touch splits when the key was provided (agents may omit).
            if (array_key_exists('splits', $data)) {
                AccountMoveSplitsRepository::replaceForMove($id, (float)$data['summ'], $splits);
            }
            if ($ownTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        LedgerReconciliationsRepository::refreshTodaySystemBalance((int)$data['account_id']);
        EventBus::emit('ledger.moves.saved', ['id' => $id, 'is_new' => false, 'source' => 'update']);
    }

    /** @param array<string,mixed> $data */
    private static function persistRm01Flags(int $id, array $data): void
    {
        $sets = [];
        $params = [];
        foreach (
            [
                'IS_REFUND' => !empty($data['is_refund']) ? 1 : 0,
                'REFUND_OF_MOVE_ID' => (int)($data['refund_of_move_id'] ?? 0),
                'ID_PROCEDURE_TYPE' => (int)($data['procedure_type_id'] ?? 0),
                'DT_LINKED_RECEIVE' => (int)($data['dt_linked_receive'] ?? 0),
                'DT_ACCRUAL_START' => (int)($data['dt_accrual_start'] ?? 0),
                'DT_ACCRUAL_END' => (int)($data['dt_accrual_end'] ?? 0),
                'ACCRUAL_MONTHS' => (int)($data['accrual_months'] ?? 0),
            ] as $col => $val
        ) {
            if (Database::columnExists('base_account_moves', $col)) {
                $sets[] = $col . ' = ?';
                $params[] = $val;
            }
        }
        if ($sets === []) {
            return;
        }
        $params[] = $id;
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves SET ' . implode(', ', $sets) . ' WHERE ID = ? AND DELETED = 0'
        );
        $st->execute($params);
    }

    /**
     * Candidates for refund pair search (same account, opposite direction preferred).
     *
     * @return list<array{id:int,dt:int,summ:float,direction:int,descr:string,type_id:int,type_name:string}>
     */
    /**
     * Candidates for refund pair: same account, recent non-deleted moves.
     * Prefer opposite direction and (when $preferSumm > 0) similar amount.
     *
     * @return list<array{id:int,dt:int,summ:float,direction:int,descr:string,type_id:int,type_name:string}>
     */
    public static function searchRefundPairs(
        int $accountId,
        int $excludeId,
        string $q = '',
        int $limit = 20,
        int $preferDirection = 0,
        float $preferSumm = 0.0
    ): array {
        if ($accountId < 1 || !Database::tableExists('base_account_moves')) {
            return [];
        }
        $limit = max(1, min(50, $limit));
        $fetch = max($limit * 4, 40);
        $sql = 'SELECT m.ID, m.DT, m.SUMM, m.DIRECTION, m.DESCR, m.ID_TYPE, t.NAME AS TYPE_NAME
                FROM base_account_moves m
                LEFT JOIN base_account_move_types t ON t.ID = m.ID_TYPE
                WHERE m.DELETED = 0 AND m.UNCONFIRMED = 0 AND m.ID_ACCOUNT = ? AND m.ID <> ?';
        $params = [$accountId, max(0, $excludeId)];
        $q = trim($q);
        if ($q !== '') {
            if (ctype_digit($q)) {
                $sql .= ' AND m.ID = ?';
                $params[] = (int)$q;
            } else {
                $sql .= ' AND (m.DESCR LIKE ? OR t.NAME LIKE ?)';
                $like = '%' . $q . '%';
                $params[] = $like;
                $params[] = $like;
            }
        }
        $sql .= ' ORDER BY m.DT DESC, m.ID DESC LIMIT ' . $fetch;
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        $rows = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $dir = (int)$r['DIRECTION'];
            $summ = (float)$r['SUMM'];
            $score = 0;
            if ($preferDirection !== 0 && $dir === $preferDirection) {
                $score += 100;
            }
            if ($preferSumm > 0) {
                $diff = abs($summ - $preferSumm);
                if ($diff < 0.01) {
                    $score += 50;
                } elseif ($diff <= $preferSumm * 0.05) {
                    $score += 25;
                }
            }
            $rows[] = [
                'id' => (int)$r['ID'],
                'dt' => (int)$r['DT'],
                'summ' => $summ,
                'direction' => $dir,
                'descr' => (string)$r['DESCR'],
                'type_id' => (int)$r['ID_TYPE'],
                'type_name' => (string)($r['TYPE_NAME'] ?? ''),
                '_score' => $score,
            ];
        }
        usort($rows, static function (array $a, array $b): int {
            if ($a['_score'] !== $b['_score']) {
                return $b['_score'] <=> $a['_score'];
            }
            if ($a['dt'] !== $b['dt']) {
                return $b['dt'] <=> $a['dt'];
            }
            return $b['id'] <=> $a['id'];
        });
        $out = [];
        foreach (array_slice($rows, 0, $limit) as $r) {
            unset($r['_score']);
            $out[] = $r;
        }
        return $out;
    }

    /**
     * Create paired transfer moves.
     * @return array{from_id:int,to_id:int}
     */
    public static function createTransfer(
        int $typeId,
        int $accountFrom,
        int $accountTo,
        float $summ,
        int $dt,
        string $descr
    ): array {
        if ($accountFrom < 1 || $accountTo < 1) {
            throw new InvalidArgumentException(t('ledger.moves.err.account_to'));
        }
        if ($accountFrom === $accountTo) {
            throw new InvalidArgumentException(t('ledger.moves.err.same_account'));
        }
        if ($summ <= 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.sum'));
        }
        $type = AccountMoveTypesRepository::find($typeId);
        if (!$type || empty($type['linked_enabled'])) {
            throw new InvalidArgumentException(t('ledger.moves.err.type'));
        }
        if ($dt < 1) {
            $dt = time();
        }
        LedgerAccountAcl::assertCanWrite($accountFrom);
        LedgerAccountAcl::assertCanWrite($accountTo);
        PeriodLockGuard::assertTransferWritable($accountFrom, $accountTo, $dt);

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            $uid = Auth::userId();
            $now = time();
            // Always debit source / credit destination (ignore type.direction — it swapped UI).
            $dirFrom = -1;
            $dirTo = 1;

            $fromId = self::create([
                'account_id' => $accountFrom,
                'type_id' => $typeId,
                'direction' => $dirFrom,
                'summ' => $summ,
                'descr' => $descr,
                'dt' => $dt,
                'dt_create' => $now,
                'user_create' => $uid,
                'unconfirmed' => 0,
                'payment_id' => 0,
                'supplier_id' => 0,
                'user_payment' => 0,
                'fund_movement_id' => 0,
                'act2_in' => 0,
                'act2_not_req' => 0,
                'dt_promised' => 0,
                'promise_executed' => 0,
                'linked_id' => 0,
                'account_to' => $accountTo,
                'deleted' => 0,
            ]);
            $toId = self::create([
                'account_id' => $accountTo,
                'type_id' => $typeId,
                'direction' => $dirTo,
                'summ' => $summ,
                'descr' => $descr,
                'dt' => $dt,
                'dt_create' => $now,
                'user_create' => $uid,
                'unconfirmed' => 0,
                'payment_id' => 0,
                'supplier_id' => 0,
                'user_payment' => 0,
                'fund_movement_id' => 0,
                'act2_in' => 0,
                'act2_not_req' => 0,
                'dt_promised' => 0,
                'promise_executed' => 0,
                'linked_id' => $fromId,
                'account_to' => $accountFrom,
                'deleted' => 0,
            ]);
            $pdo->prepare('UPDATE base_account_moves SET ID_MOVEMENT_LINKED = ? WHERE ID = ?')
                ->execute([$toId, $fromId]);
            $pdo->commit();
            return ['from_id' => $fromId, 'to_id' => $toId];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /**
     * Promote a single (non-paired) move into a transfer: keep it as the debit (from) leg,
     * create the credit (to) leg, set mutual ID_MOVEMENT_LINKED. Bank tx_map on from-id stays.
     *
     * @return array{from_id:int,to_id:int}
     */
    public static function convertToTransfer(int $moveId, int $typeId, int $accountTo): array
    {
        $row = self::find($moveId);
        if (!$row || (int)($row['deleted'] ?? 0) > 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $moveId]));
        }
        if (self::isTransferMove($row)) {
            throw new InvalidArgumentException(t('ledger.moves.err.use_transfer_form'));
        }
        $accountFrom = (int)($row['account_id'] ?? 0);
        if ($accountFrom < 1 || $accountTo < 1) {
            throw new InvalidArgumentException(t('ledger.moves.err.account_to'));
        }
        if ($accountFrom === $accountTo) {
            throw new InvalidArgumentException(t('ledger.moves.err.same_account'));
        }
        $summ = abs((float)($row['summ'] ?? 0));
        if ($summ <= 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.sum'));
        }
        $type = AccountMoveTypesRepository::find($typeId);
        if (!$type || empty($type['linked_enabled'])) {
            throw new InvalidArgumentException(t('ledger.moves.err.transfer_type'));
        }
        $dt = (int)($row['dt'] ?? 0);
        if ($dt < 1) {
            $dt = time();
        }
        $descr = (string)($row['descr'] ?? '');
        $uid = Auth::userId();
        $now = time();
        LedgerAccountAcl::assertCanWrite($accountFrom);
        LedgerAccountAcl::assertCanWrite($accountTo);
        PeriodLockGuard::assertTransferWritable($accountFrom, $accountTo, $dt);
        PeriodLockGuard::assertMoveWritable($row, $accountFrom, $dt);

        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            LedgerMoveRevisionsRepository::record($moveId, 'update', $row);
            $toId = self::create([
                'account_id' => $accountTo,
                'type_id' => $typeId,
                'direction' => 1,
                'summ' => $summ,
                'descr' => $descr,
                'dt' => $dt,
                'dt_create' => $now,
                'user_create' => $uid,
                'unconfirmed' => 0,
                'payment_id' => 0,
                'supplier_id' => 0,
                'user_payment' => 0,
                'fund_movement_id' => 0,
                'act2_in' => 0,
                'act2_not_req' => 0,
                'dt_promised' => 0,
                'promise_executed' => 0,
                'linked_id' => $moveId,
                'account_to' => $accountFrom,
                'deleted' => 0,
            ]);
            $st = $pdo->prepare(
                'UPDATE base_account_moves SET
                 ID_TYPE = ?, DIRECTION = -1, SUMM = ?, DESCR = ?, DT = ?,
                 ID_ACCOUNT_TO = ?, ID_MOVEMENT_LINKED = ?,
                 UNCONFIRMED = 0, ID_PAYMENT = 0, ID_SUPPLIER = 0, ID_USER_PAYMENT = 0,
                 ID_FUND_MOVEMENT = 0, ID_ACT2_IN = 0, ACT2_NOT_REQ = 0,
                 DT_PROMISED = 0, PROMISE_EXECUTED = 0,
                 ID_USER_UPDATE = ?, DT_UPDATE = ?
                 WHERE ID = ? AND DELETED = 0 AND ID_MOVEMENT_LINKED = 0'
            );
            $st->execute([$typeId, $summ, $descr, $dt, $accountTo, $toId, $uid, $now, $moveId]);
            if ($st->rowCount() < 1) {
                throw new RuntimeException(t('ledger.moves.err.convert_race'));
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        LedgerReconciliationsRepository::refreshTodaySystemBalance($accountFrom);
        LedgerReconciliationsRepository::refreshTodaySystemBalance($accountTo);
        return ['from_id' => $moveId, 'to_id' => $toId];
    }

    /**
     * Auto-DPS from staff payment (oper do=3).
     * @param array<string,mixed> $payment row from PaymentsRepository::find
     * @return int move id or 0 if skipped
     */
    public static function createFromPayment(array $payment): int
    {
        $paymentId = (int)($payment['id'] ?? 0);
        $account = (int)($payment['account'] ?? 0);
        $direction = (int)($payment['direction'] ?? 0);
        $sum = (float)($payment['sum'] ?? 0);
        if ($paymentId < 1 || $account < 1 || $direction >= 0 || $sum == 0.0) {
            return 0;
        }
        if (self::hasMoveForPayment($paymentId)) {
            return 0;
        }

        $type = AccountMoveTypesRepository::findFotByPaymentAccount($account);
        if (!$type) {
            throw new RuntimeException(t('ledger.err.fot_type_missing', ['account' => $account]));
        }
        $accountId = (int)($payment['ledger_account_override'] ?? 0);
        if ($accountId < 1) {
            $accountId = (int)($type['account_id'] ?? 0);
        }
        if ($accountId < 1) {
            throw new RuntimeException('Type has no default account: #' . (int)$type['id']);
        }
        $dir = (int)($type['direction'] ?? -1);
        if ($dir !== -1 && $dir !== 1) {
            throw new RuntimeException(t('ledger.moves.err.type_not_report'));
        }
        $dt = (int)($payment['dt'] ?? time());
        $payDescr = (string)($payment['descr'] ?? '');
        if (class_exists('DayPayroll', false) && DayPayroll::isPayoutDescr($payDescr)) {
            $payDescr = DayPayroll::maskDescr($payDescr);
        } elseif (method_exists(self::class, 'descrForList')) {
            $payDescr = self::descrForList($payDescr);
        }
        $descr = t('ledger.move.from_payment', ['id' => $paymentId]);
        if ($payDescr !== '') {
            $descr .= ': ' . mb_strimwidth($payDescr, 0, 120, '…');
        }

        $userCreate = Auth::userId();
        if ($userCreate < 1) {
            $userCreate = (int)($payment['user_id'] ?? 0);
        }

        // Auto-DPS from a staff payment (incl. freelancer cash requests): target account is
        // system-configured (day_pay.account_id / FOT move type), not user-picked — skip user ACL.
        // PeriodLockGuard still runs inside create().
        return LedgerAccountAcl::runSystem(static function () use (
            $accountId,
            $type,
            $dir,
            $sum,
            $descr,
            $dt,
            $userCreate,
            $paymentId,
            $payment
        ): int {
            return self::create([
                'account_id' => $accountId,
                'type_id' => (int)$type['id'],
                'direction' => $dir,
                'summ' => abs($sum),
                'descr' => $descr,
                'dt' => $dt,
                'dt_create' => time(),
                'user_create' => $userCreate,
                'unconfirmed' => 0,
                'payment_id' => $paymentId,
                'supplier_id' => 0,
                'user_payment' => (int)($payment['user_id'] ?? 0),
                'fund_movement_id' => 0,
                'linked_id' => 0,
                'account_to' => 0,
                'deleted' => 0,
                'incass_id' => 0,
            ]);
        });
    }

    /** @param array<string,mixed>|null $type */
    public static function fotKind(?array $type): int
    {
        if (!is_array($type)) {
            return 0;
        }
        return AccountMoveTypesRepository::normalizeFotKind((int)($type['fot_kind'] ?? 0));
    }

    /** @param array<string,mixed>|null $type */
    public static function isFotType(?array $type): bool
    {
        return self::fotKind($type) > 0;
    }

    /**
     * Duplicate one move as a new draft dated now; opens for edit after bulk redirect.
     * Does not copy linked twin pairing.
     */
    public static function copyAndEnter(int $id): int
    {
        $src = self::find($id);
        if (!$src || (int)($src['deleted'] ?? 0) > 0) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $id]));
        }
        $now = time();
        $mark = t('ledger.moves.copy_mark');
        $descr = trim((string)($src['descr'] ?? ''));
        if ($descr === '') {
            $descr = $mark;
        } elseif (mb_stripos($descr, $mark) === false) {
            $descr = $mark . "\n" . $descr;
        }
        return self::create([
            'account_id' => (int)$src['account_id'],
            'type_id' => (int)$src['type_id'],
            'direction' => (int)$src['direction'],
            'summ' => (float)$src['summ'],
            'descr' => $descr,
            'dt' => $now,
            'dt_create' => $now,
            'user_create' => Auth::userId(),
            'unconfirmed' => (int)($src['unconfirmed'] ?? 1),
            'payment_id' => (int)($src['payment_id'] ?? 0),
            'supplier_id' => (int)($src['supplier_id'] ?? 0),
            'user_payment' => (int)($src['user_payment'] ?? 0),
            'fund_movement_id' => (int)($src['fund_movement_id'] ?? 0),
            'act2_in' => (int)($src['act2_in'] ?? 0),
            'act2_not_req' => (int)($src['act2_not_req'] ?? 0),
            'dt_promised' => (int)($src['dt_promised'] ?? 0),
            'promise_executed' => (int)($src['promise_executed'] ?? 0),
            'linked_id' => 0,
            'account_to' => 0,
            'deleted' => 0,
        ]);
    }

    /**
     * @param list<int> $ids
     * @return int
     */
    public static function setUnconfirmedByIds(array $ids, int $unconfirmed): int
    {
        $ids = self::sanitizeIds($ids);
        if ($ids === []) {
            return 0;
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $flag = $unconfirmed ? 1 : 0;
        // Only rows whose flag really changes: listeners (funds CAPUSE, budget caches) get one event per move.
        $sel = Database::pdo()->prepare(
            "SELECT ID FROM base_account_moves WHERE ID IN ($ph) AND DELETED = 0 AND UNCONFIRMED <> ?"
        );
        $sel->execute(array_merge($ids, [$flag]));
        $changed = array_map('intval', $sel->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if ($changed === []) {
            return 0;
        }
        $ph2 = implode(',', array_fill(0, count($changed), '?'));
        $st = Database::pdo()->prepare("UPDATE base_account_moves SET UNCONFIRMED = ? WHERE ID IN ($ph2) AND DELETED = 0");
        $st->execute(array_merge([$flag], $changed));
        $n = $st->rowCount();
        foreach ($changed as $id) {
            EventBus::emit('ledger.moves.saved', ['id' => $id, 'is_new' => false, 'source' => 'unconfirmed']);
        }
        return $n;
    }

    /**
     * Bulk set move type (single-side moves only; transfers skipped).
     *
     * @param list<int> $ids
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function setTypeByIds(array $ids, int $typeId): array
    {
        $done = 0;
        $skipped = [];
        $ids = self::sanitizeIds($ids);
        if ($ids === []) {
            return ['done' => 0, 'skipped' => []];
        }
        if ($typeId < 1) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.bulk.err.type_required')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        $type = AccountMoveTypesRepository::find($typeId);
        if (!$type || (int)($type['enabled'] ?? 0) < 1) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.type')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        if (!empty($type['linked_enabled'])) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.bulk.err.type_transfer')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        if (!AccountMoveTypesRepository::isReportLeaf($type)) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.type_not_report')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        $uid = Auth::userId() ?: 0;
        $now = time();
        $typeProcedureType = (int)($type['procedure_type_id'] ?? 0);
        $hasProcTypeCol = Database::columnExists('base_account_moves', 'ID_PROCEDURE_TYPE');
        $setSql = 'UPDATE base_account_moves
             SET ID_TYPE = ?, ID_USER_UPDATE = ?, DT_UPDATE = ?';
        if ($hasProcTypeCol && $typeProcedureType > 0) {
            $setSql .= ', ID_PROCEDURE_TYPE = ?';
        }
        $setSql .= ' WHERE ID = ? AND DELETED = 0 AND ID_MOVEMENT_LINKED = 0';
        $st = Database::pdo()->prepare($setSql);
        foreach ($ids as $id) {
            $row = self::find($id);
            if (!$row || (int)($row['deleted'] ?? 0) > 0) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.not_found', ['id' => $id])];
                continue;
            }
            if (self::isTransferMove($row)) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.use_transfer_form')];
                continue;
            }
            try {
                LedgerAccountAcl::assertCanWrite((int)$row['account_id']);
                PeriodLockGuard::assertMoveWritable($row);
            } catch (InvalidArgumentException $e) {
                $skipped[] = ['id' => $id, 'reason' => $e->getMessage()];
                continue;
            }
            $sameType = (int)($row['type_id'] ?? 0) === $typeId;
            $sameCat = !$hasProcTypeCol || $typeProcedureType < 1
                || (int)($row['procedure_type_id'] ?? 0) === $typeProcedureType;
            if ($sameType && $sameCat) {
                $done++;
                continue;
            }
            LedgerMoveRevisionsRepository::record($id, 'update', $row);
            $params = [$typeId, $uid, $now];
            if ($hasProcTypeCol && $typeProcedureType > 0) {
                $params[] = $typeProcedureType;
            }
            $params[] = $id;
            $st->execute($params);
            if ($st->rowCount() > 0 || $sameType) {
                $done++;
                EventBus::emit('ledger.moves.saved', ['id' => $id, 'is_new' => false, 'source' => 'set_type']);
            } else {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.use_transfer_form')];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Bulk set P&L direction (procedure_type id / ID_PROCEDURE_TYPE). 0 = shared / clear.
     *
     * @param list<int> $ids
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function setProcedureTypeByIds(array $ids, int $procedureTypeId): array
    {
        $done = 0;
        $skipped = [];
        $ids = self::sanitizeIds($ids);
        if ($ids === []) {
            return ['done' => 0, 'skipped' => []];
        }
        if (!Database::columnExists('base_account_moves', 'ID_PROCEDURE_TYPE')) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.bulk.err.procedure_type_unsupported')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        $procedureTypeId = max(0, $procedureTypeId);
        if ($procedureTypeId > 0) {
            $names = self::procedureTypeNames();
            if (!isset($names[$procedureTypeId])) {
                foreach ($ids as $id) {
                    $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.bulk.err.procedure_type_required')];
                }
                return ['done' => 0, 'skipped' => $skipped];
            }
        }
        $uid = Auth::userId() ?: 0;
        $now = time();
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves
             SET ID_PROCEDURE_TYPE = ?, ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID = ? AND DELETED = 0 AND ID_MOVEMENT_LINKED = 0'
        );
        foreach ($ids as $id) {
            $row = self::find($id);
            if (!$row || (int)($row['deleted'] ?? 0) > 0) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.not_found', ['id' => $id])];
                continue;
            }
            if (self::isTransferMove($row)) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.use_transfer_form')];
                continue;
            }
            if ((int)($row['procedure_type_id'] ?? 0) === $procedureTypeId) {
                $done++;
                continue;
            }
            $st->execute([$procedureTypeId, $uid, $now, $id]);
            if ($st->rowCount() > 0) {
                $done++;
                EventBus::emit('ledger.moves.saved', ['id' => $id, 'is_new' => false, 'source' => 'set_procedure_type']);
            } else {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.use_transfer_form')];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /** @return array<int,string> procedure_type id => name */
    public static function procedureTypeNames(): array
    {
        if (class_exists('ProcedureTypesRepository', false)) {
            $out = [];
            foreach (ProcedureTypesRepository::names() as $ptid => $ptname) {
                $out[(int)$ptid] = (string)$ptname;
            }
            return $out;
        }
        if (!Database::tableExists('base_procedure_types')) {
            return [];
        }
        $out = [];
        foreach (Database::pdo()->query('SELECT ID, TYPE FROM base_procedure_types ORDER BY TYPE') as $r) {
            $out[(int)$r['ID']] = (string)$r['TYPE'];
        }
        return $out;
    }

    /**
     * Bulk set ledger account (bank/cash) on single-side moves; transfers skipped.
     *
     * @param list<int> $ids
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function setAccountByIds(array $ids, int $accountId): array
    {
        $done = 0;
        $skipped = [];
        $ids = self::sanitizeIds($ids);
        if ($ids === []) {
            return ['done' => 0, 'skipped' => []];
        }
        if ($accountId < 1) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.bulk.err.account_required')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        $account = LedgerAccountsRepository::find($accountId);
        if (!$account || (int)($account['enabled'] ?? 0) < 1) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.account')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        try {
            LedgerAccountAcl::assertCanWrite($accountId);
        } catch (InvalidArgumentException $e) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => $e->getMessage()];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        $uid = Auth::userId() ?: 0;
        $now = time();
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves
             SET ID_ACCOUNT = ?, ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID = ? AND DELETED = 0 AND ID_MOVEMENT_LINKED = 0'
        );
        $touchedAccounts = [$accountId => true];
        foreach ($ids as $id) {
            $row = self::find($id);
            if (!$row || (int)($row['deleted'] ?? 0) > 0) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.not_found', ['id' => $id])];
                continue;
            }
            if (self::isTransferMove($row)) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.use_transfer_form')];
                continue;
            }
            $oldAccountId = (int)($row['account_id'] ?? 0);
            if ($oldAccountId === $accountId) {
                $done++;
                continue;
            }
            try {
                LedgerAccountAcl::assertCanWrite($oldAccountId);
                LedgerAccountAcl::assertCanWrite($accountId);
                PeriodLockGuard::assertMoveWritable($row, $accountId, (int)$row['dt']);
            } catch (InvalidArgumentException $e) {
                $skipped[] = ['id' => $id, 'reason' => $e->getMessage()];
                continue;
            }
            LedgerMoveRevisionsRepository::record($id, 'update', $row);
            $st->execute([$accountId, $uid, $now, $id]);
            if ($st->rowCount() > 0) {
                $done++;
                if ($oldAccountId > 0) {
                    $touchedAccounts[$oldAccountId] = true;
                }
            } else {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.use_transfer_form')];
            }
        }
        foreach (array_keys($touchedAccounts) as $aid) {
            LedgerReconciliationsRepository::refreshTodaySystemBalance((int)$aid);
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Bulk set counterparty on moves whose type requires one.
     *
     * @param list<int> $ids
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function setSupplierByIds(array $ids, int $supplierId): array
    {
        $done = 0;
        $skipped = [];
        $ids = self::sanitizeIds($ids);
        if ($ids === []) {
            return ['done' => 0, 'skipped' => []];
        }
        if ($supplierId < 1) {
            foreach ($ids as $id) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.bulk.err.supplier_required')];
            }
            return ['done' => 0, 'skipped' => $skipped];
        }
        if (class_exists('SuppliersRepository')) {
            $sup = SuppliersRepository::find($supplierId);
            if (!$sup) {
                foreach ($ids as $id) {
                    $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.supplier')];
                }
                return ['done' => 0, 'skipped' => $skipped];
            }
        }
        $typeCache = [];
        $uid = Auth::userId() ?: 0;
        $now = time();
        $st = Database::pdo()->prepare(
            'UPDATE base_account_moves
             SET ID_SUPPLIER = ?, ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID = ? AND DELETED = 0'
        );
        foreach ($ids as $id) {
            $row = self::find($id);
            if (!$row || (int)($row['deleted'] ?? 0) > 0) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.not_found', ['id' => $id])];
                continue;
            }
            if (self::isTransferMove($row)) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.use_transfer_form')];
                continue;
            }
            $typeId = (int)($row['type_id'] ?? 0);
            if (!array_key_exists($typeId, $typeCache)) {
                $typeCache[$typeId] = $typeId > 0 ? AccountMoveTypesRepository::find($typeId) : null;
            }
            $type = $typeCache[$typeId];
            if (!$type || empty($type['supplier_enabled'])) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.supplier_not_needed')];
                continue;
            }
            if ((int)($row['supplier_id'] ?? 0) === $supplierId) {
                $done++;
                continue;
            }
            $st->execute([$supplierId, $uid, $now, $id]);
            if ($st->rowCount() > 0) {
                $done++;
            } else {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.not_found', ['id' => $id])];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Soft-delete; cascades to linked twin.
     * @param list<int> $ids
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function softDeleteByIds(array $ids): array
    {
        $done = 0;
        $skipped = [];
        $deletedIds = [];
        foreach (self::sanitizeIds($ids) as $id) {
            $row = self::find($id);
            if (!$row || (int)$row['deleted'] > 0) {
                continue;
            }
            try {
                LedgerAccountAcl::assertCanWrite((int)$row['account_id']);
                PeriodLockGuard::assertMoveWritable($row);
                $linked = (int)$row['linked_id'];
                $twin = null;
                if ($linked > 0) {
                    $twin = self::find($linked);
                    if ($twin && (int)($twin['deleted'] ?? 0) < 1) {
                        LedgerAccountAcl::assertCanWrite((int)$twin['account_id']);
                        PeriodLockGuard::assertMoveWritable($twin);
                    }
                }
            } catch (InvalidArgumentException $e) {
                $skipped[] = ['id' => $id, 'reason' => $e->getMessage()];
                continue;
            }
            $pdo = Database::pdo();
            LedgerMoveRevisionsRepository::record($id, 'delete', $row);
            $pdo->prepare('UPDATE base_account_moves SET DELETED = 1, ID_USER_UPDATE = ?, DT_UPDATE = ? WHERE ID = ?')
                ->execute([Auth::userId(), time(), $id]);
            AccountMoveSplitsRepository::deleteForMove($id);
            $deletedIds[] = $id;
            $linked = (int)$row['linked_id'];
            if ($linked > 0) {
                $twin = $twin ?? self::find($linked);
                if ($twin && (int)($twin['deleted'] ?? 0) < 1) {
                    LedgerMoveRevisionsRepository::record($linked, 'delete', $twin);
                }
                $pdo->prepare('UPDATE base_account_moves SET DELETED = 1, ID_USER_UPDATE = ?, DT_UPDATE = ? WHERE ID = ?')
                    ->execute([Auth::userId(), time(), $linked]);
                AccountMoveSplitsRepository::deleteForMove($linked);
                $deletedIds[] = $linked;
                if ($twin) {
                    LedgerReconciliationsRepository::refreshTodaySystemBalance((int)$twin['account_id']);
                }
            }
            LedgerReconciliationsRepository::refreshTodaySystemBalance((int)$row['account_id']);
            $done++;
        }
        if ($deletedIds !== []) {
            EventBus::emit('ledger.moves.deleted', [
                'ids' => array_values(array_unique($deletedIds)),
            ]);
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Apply a revision snapshot (fields + splits). Caller must check ACL/period lock.
     *
     * @param array<string,mixed> $snap
     */
    public static function restoreFromSnapshot(int $id, array $snap): void
    {
        if ($id < 1 || !Database::tableExists('base_account_moves')) {
            throw new InvalidArgumentException(t('ledger.moves.err.not_found', ['id' => $id]));
        }
        $pdo = Database::pdo();
        $uid = Auth::userId() ?: 0;
        $now = time();
        $accountId = (int)($snap['account_id'] ?? 0);
        $typeId = (int)($snap['type_id'] ?? 0);
        $direction = (int)($snap['direction'] ?? 0);
        $summ = (float)($snap['summ'] ?? 0);
        $descr = (string)($snap['descr'] ?? '');
        $dt = (int)($snap['dt'] ?? 0);
        $unconfirmed = (int)($snap['unconfirmed'] ?? 0);
        $paymentId = (int)($snap['payment_id'] ?? 0);
        $supplierId = (int)($snap['supplier_id'] ?? 0);
        $userPayment = (int)($snap['user_payment'] ?? 0);
        $fundMovementId = (int)($snap['fund_movement_id'] ?? 0);
        $act2In = (int)($snap['act2_in'] ?? 0);
        $act2NotReq = (int)($snap['act2_not_req'] ?? 0);
        $dtPromised = (int)($snap['dt_promised'] ?? 0);
        $promiseExecuted = (int)($snap['promise_executed'] ?? 0);
        $accountTo = (int)($snap['account_to'] ?? 0);
        $linkedId = (int)($snap['linked_id'] ?? 0);
        $deleted = (int)($snap['deleted'] ?? 0) > 0 ? 1 : 0;

        $st = $pdo->prepare(
            'UPDATE base_account_moves SET
             ID_ACCOUNT = ?, ID_TYPE = ?, DIRECTION = ?, SUMM = ?, DESCR = ?, DT = ?,
             UNCONFIRMED = ?, ID_PAYMENT = ?, ID_SUPPLIER = ?, ID_USER_PAYMENT = ?,
             ID_FUND_MOVEMENT = ?, ID_ACT2_IN = ?, ACT2_NOT_REQ = ?,
             DT_PROMISED = ?, PROMISE_EXECUTED = ?,
             ID_ACCOUNT_TO = ?, ID_MOVEMENT_LINKED = ?, DELETED = ?,
             ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID = ?'
        );
        $st->execute([
            $accountId, $typeId, $direction, $summ, $descr, $dt,
            $unconfirmed, $paymentId, $supplierId, $userPayment,
            $fundMovementId, $act2In, $act2NotReq,
            $dtPromised, $promiseExecuted,
            $accountTo, $linkedId, $deleted,
            $uid, $now, $id,
        ]);
        if (Database::columnExists('base_account_moves', 'ID_SOURCE')) {
            $pdo->prepare('UPDATE base_account_moves SET ID_SOURCE = ? WHERE ID = ?')
                ->execute([(int)($snap['source_id'] ?? 0), $id]);
        }
        self::persistRm01Flags($id, $snap);
        $splits = is_array($snap['splits'] ?? null) ? $snap['splits'] : [];
        if ($deleted > 0) {
            AccountMoveSplitsRepository::deleteForMove($id);
        } else {
            AccountMoveSplitsRepository::replaceForMove($id, $summ, $splits);
        }
        LedgerReconciliationsRepository::refreshTodaySystemBalance($accountId);
        if ($accountTo > 0) {
            LedgerReconciliationsRepository::refreshTodaySystemBalance($accountTo);
        }
        EventBus::emit('ledger.moves.saved', ['id' => $id, 'is_new' => false, 'source' => 'restore']);
    }

    public static function directionLabel(int $dir): string
    {
        $key = 'ledger.dir.' . $dir;
        $label = t($key);
        return $label !== $key ? $label : (string)$dir;
    }

    /**
     * Attach receipt act (base_acts2_in) to moves that still need one (oper setAct2).
     *
     * @param list<int> $ids
     * @return array{done:int,skipped:list<array{id:int,reason:string}>}
     */
    public static function attachAct2In(array $ids, int $actId): array
    {
        $done = 0;
        $skipped = [];
        $actId = max(0, $actId);
        if ($actId < 1 || !class_exists('Acts2InRepository') || !Acts2InRepository::find($actId)) {
            throw new InvalidArgumentException(t('ledger.moves.attach_act.err.act'));
        }
        foreach (self::sanitizeIds($ids) as $id) {
            $row = self::find($id);
            if (!$row || (int)$row['deleted'] > 0) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.err.not_found', ['id' => $id])];
                continue;
            }
            if ((int)($row['act2_in'] ?? 0) > 0) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.attach_act.err.already')];
                continue;
            }
            if (!empty($row['act2_not_req'])) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.attach_act.err.not_req')];
                continue;
            }
            $type = AccountMoveTypesRepository::find((int)$row['type_id']);
            if (!$type || empty($type['act_in_enabled'])) {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.attach_act.err.type')];
                continue;
            }
            $st = Database::pdo()->prepare(
                'UPDATE base_account_moves
                 SET ID_ACT2_IN = ?, ID_USER_UPDATE = ?, DT_UPDATE = ?
                 WHERE ID = ? AND DELETED = 0 AND ID_ACT2_IN = 0 AND ACT2_NOT_REQ = 0'
            );
            $st->execute([$actId, Auth::userId(), time(), $id]);
            if ($st->rowCount() > 0) {
                $done++;
            } else {
                $skipped[] = ['id' => $id, 'reason' => t('ledger.moves.attach_act.err.already')];
            }
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    private static function parseDt(string $raw): int
    {
        $raw = trim($raw);
        if ($raw === '') {
            return 0;
        }
        if (ctype_digit($raw)) {
            return (int)$raw;
        }
        $ts = strtotime(str_replace('T', ' ', $raw));
        return $ts !== false ? $ts : 0;
    }

    /** Promised payout day; empty / epoch → off (oper 01.01.70). */
    private static function parsePromisedDt(string $raw): int
    {
        $ts = self::parseDt($raw);
        if ($ts < 1) {
            return 0;
        }
        // Treat unix epoch calendar day as "off".
        if ((int)date('Y', $ts) <= 1970) {
            return 0;
        }
        return self::dayStart($ts);
    }

    private static function dayStart(int $ts): int
    {
        if ($ts < 1) {
            return 0;
        }
        return mktime(0, 0, 0, (int)date('n', $ts), (int)date('j', $ts), (int)date('Y', $ts)) ?: $ts;
    }

    /**
     * List/display description without machine tags (oper day-payroll PIN/ADMIN tags).
     * Full DESCR stays intact on edit.
     */
    public static function descrForList(string $descr): string
    {
        $descr = (string)preg_replace('/\s*\[\[PIN:\d{4}\]\]/', '', $descr);
        $descr = (string)preg_replace('/\s*\[\[ADMIN:\d+\]\]/', '', $descr);
        return trim($descr);
    }

    /** @param array<string,mixed> $row */
    private static function castRow(array $row): array
    {
        foreach ([
            'id', 'account_id', 'type_id', 'direction', 'dt', 'dt_create', 'user_create',
            'unconfirmed', 'deleted', 'payment_id', 'supplier_id', 'user_payment',
            'linked_id', 'account_to', 'fund_movement_id', 'source_id', 'user_update', 'dt_update',
            'act2_in', 'act2_not_req', 'dt_promised', 'promise_executed', 'fot_alloc_ack',
            'is_split', 'is_refund', 'refund_of_move_id', 'procedure_type_id', 'dt_linked_receive',
            'dt_accrual_start', 'dt_accrual_end', 'accrual_months',
        ] as $k) {
            if (array_key_exists($k, $row)) {
                $row[$k] = (int)$row[$k];
            }
        }
        $row['summ'] = (float)($row['summ'] ?? 0);
        $row['descr'] = (string)($row['descr'] ?? '');
        if (!isset($row['splits']) || !is_array($row['splits'])) {
            $row['splits'] = [];
        }
        return $row;
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private static function sanitizeIds(array $ids): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));
    }
}
