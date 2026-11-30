<?php
declare(strict_types=1);

final class FundMovementsRepository
{
    /** CAPUSE=-1, REFUND=+1, REVAL=-1, DEVAL=+1, DESTROY=+1, ACCRUE=+1, TRANSFER_OUT=-1, TRANSFER_IN=+1 */
    public const TYPE_CAPUSE = 1;
    public const TYPE_REFUND = 2;
    public const TYPE_REVAL = 3;
    public const TYPE_DEVAL = 4;
    public const TYPE_DESTROY = 5;
    /** Accumulating fund: accrual by rule or manual (no cash movement, DPS not required). */
    public const TYPE_ACCRUE = 6;
    /** Internal fund-to-fund transfer, outgoing side (no DPS). */
    public const TYPE_TRANSFER_OUT = 7;
    /** Internal fund-to-fund transfer, incoming side (no DPS). */
    public const TYPE_TRANSFER_IN = 8;

    /** base_fund_movements.SRC */
    public const SRC_MANUAL = 0;
    public const SRC_RULE = 1;
    public const SRC_DPS = 2;
    public const SRC_TRANSFER = 3;

    /** @var int >0 while movement events are suppressed (batch writers emit one summary event instead). */
    private static $quiet = 0;

    /**
     * Run $fn without per-movement `funds.movement.recorded` events (accrual runner, backfill).
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function quiet(callable $fn)
    {
        self::$quiet++;
        try {
            return $fn();
        } finally {
            self::$quiet--;
        }
    }

    /** True inside a batch writer (accrual runner, DPS backfill) — per-movement extension events are suppressed. */
    public static function isQuiet(): bool
    {
        return self::$quiet > 0;
    }

    /**
     * Announce an already written movement (for writers that had to link it elsewhere first,
     * e.g. the ledger DPS link of an auto CAPUSE, so subscribers can resolve the DPS).
     */
    public static function announceById(int $id, string $action = 'create'): void
    {
        $m = self::find($id);
        if ($m !== null) {
            self::announce($action, $m);
        }
    }

    /**
     * Generic extension point: `funds.movement.recorded` {id, fund_id, type_id, direction, summ, src, action}.
     * action = create|update|delete. Subscribers must never throw into the writer.
     *
     * @param array<string,mixed> $m
     */
    private static function announce(string $action, array $m): void
    {
        if (self::$quiet > 0) {
            return;
        }
        try {
            EventBus::emit('funds.movement.recorded', [
                'action' => $action,
                'id' => (int)($m['id'] ?? 0),
                'fund_id' => (int)($m['fund_id'] ?? 0),
                'type_id' => (int)($m['type_id'] ?? 0),
                'direction' => (int)($m['direction'] ?? 0),
                'summ' => round((float)($m['summ'] ?? 0), 2),
                'src' => (int)($m['src'] ?? 0),
            ]);
        } catch (Throwable $e) {
            error_log('funds.movement.recorded: ' . $e->getMessage());
        }
    }

    /** @return array<int,int> type => direction */
    public static function typeDirections(): array
    {
        return [
            self::TYPE_CAPUSE => -1,
            self::TYPE_REFUND => 1,
            self::TYPE_REVAL => -1,
            self::TYPE_DEVAL => 1,
            self::TYPE_DESTROY => 1,
            self::TYPE_ACCRUE => 1,
            self::TYPE_TRANSFER_OUT => -1,
            self::TYPE_TRANSFER_IN => 1,
        ];
    }

    /** Types that never correspond to a cash DPS (internal bookkeeping). */
    public static function isInternalType(int $typeId): bool
    {
        return in_array($typeId, [self::TYPE_ACCRUE, self::TYPE_TRANSFER_OUT, self::TYPE_TRANSFER_IN], true);
    }

    /** @return array<string,string> */
    public static function listSortMap(): array
    {
        return ['id' => 'ID', 'fund' => 'ID_FUND', 'type' => 'ID_TYPE', 'sum' => 'SUMM'];
    }

    public static function fundBalance(int $fundId): float
    {
        if ($fundId < 1 || !Database::tableExists('base_fund_movements')) {
            return 0.0;
        }
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(DIRECTION * SUMM), 0) FROM base_fund_movements WHERE ID_FUND = ?'
        );
        $st->execute([$fundId]);
        return (float)$st->fetchColumn();
    }

    /** @return array<int,float> fund id => signed balance */
    public static function balances(): array
    {
        if (!Database::tableExists('base_fund_movements')) {
            return [];
        }
        $out = [];
        $rows = Database::pdo()->query(
            'SELECT ID_FUND, COALESCE(SUM(DIRECTION * SUMM), 0) AS BAL FROM base_fund_movements GROUP BY ID_FUND'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $out[(int)$r['ID_FUND']] = (float)$r['BAL'];
        }
        return $out;
    }

    public static function fmt(float $amount): string
    {
        return number_format(round($amount, 2), 2, '.', ' ');
    }

    /** Fund movement types that must be fully covered by linked DPS (oper DPS_REQ). */
    public static function requiresDps(int $typeId): bool
    {
        return $typeId === self::TYPE_CAPUSE;
    }

    /**
     * Linked DPS per fund movement (via ledger public API).
     *
     * @param list<int> $fmIds
     * @return array<int, list<array<string,mixed>>>
     */
    public static function linkedDps(array $fmIds): array
    {
        if (!class_exists('LedgerMovesRepository')) {
            return [];
        }
        return LedgerMovesRepository::listByFundMovements($fmIds);
    }

    /**
     * Adds dps[], dps_sum, mismatch to movement rows.
     *
     * @param list<array<string,mixed>> $items
     * @return list<array<string,mixed>>
     */
    public static function attachDps(array $items): array
    {
        $ids = [];
        foreach ($items as $it) {
            $ids[] = (int)($it['id'] ?? 0);
        }
        $linked = self::linkedDps($ids);
        foreach ($items as $i => $it) {
            $dps = $linked[(int)$it['id']] ?? [];
            $sum = 0.0;
            foreach ($dps as $d) {
                $sum += (float)$d['summ'];
            }
            $items[$i]['dps'] = $dps;
            $items[$i]['dps_sum'] = round($sum, 2);
            $items[$i]['mismatch'] = self::requiresDps((int)$it['type_id'])
                && round((float)$it['summ'], 2) !== round($sum, 2);
        }
        return $items;
    }

    /**
     * Candidate fund movements for a DPS select, grouped by fund (oper rules):
     * expense DPS → movements with capital/fund sources; income DPS → incoming movements of the DPS day.
     * Only movements not yet fully covered by DPS, plus the currently linked one.
     *
     * @return list<array{label:string,options:array<int,string>}>
     */
    public static function optionsForDps(int $currentFmId, int $direction, int $dt): array
    {
        if (!Database::tableExists('base_fund_movements')) {
            return [];
        }
        $params = [];
        if ($direction > 0) {
            $day = $dt > 0 ? $dt : time();
            $start = mktime(0, 0, 0, (int)date('n', $day), (int)date('j', $day), (int)date('Y', $day)) ?: 0;
            $where = '(DIRECTION > 0 AND ID_TYPE NOT IN (' . self::TYPE_ACCRUE . ',' . self::TYPE_TRANSFER_IN
                . ') AND DT_AMORT_START >= ? AND DT_AMORT_START <= ?)';
            $params[] = $start;
            $params[] = $start + 86399;
        } else {
            $where = '(SUMM_OUT_CAP > 0 OR SUMM_OUT_FUND > 0)';
        }
        if ($currentFmId > 0) {
            $where = '(' . $where . ' OR ID = ?)';
            $params[] = $currentFmId;
        }
        $st = Database::pdo()->prepare(
            "SELECT ID, ID_FUND, NAME, SUMM FROM base_fund_movements WHERE $where ORDER BY DT_AMORT_START DESC, ID DESC"
        );
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $ids = array_map(static function (array $r): int {
            return (int)$r['ID'];
        }, $rows);
        $linked = self::linkedDps($ids);
        $funds = FundsRepository::allRows();
        $byFund = [];
        foreach ($rows as $r) {
            $fmId = (int)$r['ID'];
            $paid = 0.0;
            foreach ($linked[$fmId] ?? [] as $d) {
                $paid += (float)$d['summ'];
            }
            $summ = round((float)$r['SUMM'], 2);
            if ($fmId !== $currentFmId && round($paid, 2) === $summ) {
                continue;
            }
            $fundId = (int)$r['ID_FUND'];
            $label = t('funds.dps.option', [
                'id' => $fmId,
                'name' => (string)$r['NAME'],
                'sum' => self::fmt($summ),
                'paid' => self::fmt($paid),
            ]);
            $byFund[$fundId][$fmId] = $label;
        }
        $out = [];
        foreach ($byFund as $fundId => $opts) {
            $out[] = ['label' => (string)($funds[$fundId]['name'] ?? ('#' . $fundId)), 'options' => $opts];
        }
        usort($out, static function (array $a, array $b): int {
            return strcmp($a['label'], $b['label']);
        });
        return $out;
    }

    /**
     * @param array{
     *   q?:string,fund_id?:int,type_id?:int,fund_type?:int,
     *   year?:int,month?:int,year_e?:int,month_e?:int,
     *   order?:string,limit?:int,offset?:int
     * } $opts
     * @return array{items:list<array<string,mixed>>,total:int}
     */
    public static function list(array $opts = []): array
    {
        if (!Database::tableExists('base_fund_movements')) {
            return ['items' => [], 'total' => 0];
        }
        $pdo = Database::pdo();
        $where = ['1=1'];
        $params = [];
        $q = trim((string)($opts['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(fm.NAME LIKE ? OR fm.DESCR LIKE ? OR CAST(fm.ID AS CHAR) = ?)';
            $params[] = '%' . $q . '%';
            $params[] = '%' . $q . '%';
            $params[] = $q;
        }
        $fundId = (int)($opts['fund_id'] ?? 0);
        if ($fundId > 0) {
            $fundIds = [$fundId];
            foreach (FundsRepository::allRows() as $r) {
                if ($r['pid'] === $fundId) {
                    $fundIds[] = $r['id'];
                }
            }
            $where[] = 'fm.ID_FUND IN (' . implode(',', array_fill(0, count($fundIds), '?')) . ')';
            foreach ($fundIds as $fid) {
                $params[] = $fid;
            }
        }
        $typeId = (int)($opts['type_id'] ?? 0);
        if ($typeId > 0) {
            $where[] = 'fm.ID_TYPE = ?';
            $params[] = $typeId;
        }
        $fundType = (int)($opts['fund_type'] ?? 0);
        $join = '';
        if ($fundType > 0 && Database::tableExists('base_funds')) {
            $join = ' INNER JOIN base_funds f ON f.ID = fm.ID_FUND ';
            $where[] = 'f.TYPE = ?';
            $params[] = $fundType;
        }
        $year = (int)($opts['year'] ?? 0);
        $month = (int)($opts['month'] ?? 0);
        $yearE = (int)($opts['year_e'] ?? $year);
        $monthE = (int)($opts['month_e'] ?? $month);
        if ($year > 0) {
            if ($month > 0) {
                $start = mktime(0, 0, 0, $month, 1, $year) ?: 0;
            } else {
                $start = mktime(0, 0, 0, 1, 1, $year) ?: 0;
            }
            if ($yearE > 0 && $monthE > 0) {
                $end = mktime(23, 59, 59, $monthE + 1, 0, $yearE) ?: 0;
            } elseif ($yearE > 0) {
                $end = mktime(23, 59, 59, 12, 31, $yearE) ?: 0;
            } elseif ($month > 0) {
                $end = mktime(23, 59, 59, $month + 1, 0, $year) ?: 0;
            } else {
                $end = mktime(23, 59, 59, 12, 31, $year) ?: 0;
            }
            $where[] = 'fm.DT_AMORT_START >= ? AND fm.DT_AMORT_START <= ?';
            $params[] = $start;
            $params[] = $end;
        }
        $sqlWhere = implode(' AND ', $where);
        $stc = $pdo->prepare("SELECT COUNT(*) FROM base_fund_movements fm $join WHERE $sqlWhere");
        $stc->execute($params);
        $total = (int)$stc->fetchColumn();
        $order = trim((string)($opts['order'] ?? '')) ?: 'fm.ID DESC';
        // qualify bare column order from ListQuery map
        if ($order !== '' && strpos($order, '.') === false) {
            $order = preg_replace('/\b(ID|ID_FUND|ID_TYPE|SUMM)\b/', 'fm.$1', $order) ?: $order;
        }
        $limit = max(0, (int)($opts['limit'] ?? 50));
        $offset = max(0, (int)($opts['offset'] ?? 0));
        $sql = "SELECT fm.ID AS id, fm.ID_FUND AS fund_id, fm.ID_TYPE AS type_id, fm.DIRECTION AS direction,
                       fm.SUMM AS summ, fm.NAME AS name, fm.DESCR AS descr, fm.DT_CREATE AS dt_create,
                       fm.ID_USER_CREATE AS user_create, fm.DT_AMORT_START AS dt_amort_start,
                       fm.SUMM_OUT_CAP AS summ_out_cap, fm.SUMM_OUT_FUND AS summ_out_fund,
                       fm.SUMM_OUT_INFL AS summ_out_infl, fm.SUMM_OUT_DESTROY AS summ_out_destroy,
                       fm.AMORT_MONTHS AS amort_months,
                       fm.RULE_ID AS rule_id, fm.PERIOD_KEY AS period_key, fm.SRC AS src
                FROM base_fund_movements fm $join WHERE $sqlWhere ORDER BY $order";
        if ($limit > 0) {
            $sql .= ' LIMIT ' . $limit . ' OFFSET ' . $offset;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return ['items' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total];
    }

    public static function find(int $id): ?array
    {
        if ($id < 1 || !Database::tableExists('base_fund_movements')) {
            return null;
        }
        $st = Database::pdo()->prepare(
            'SELECT ID AS id, ID_FUND AS fund_id, ID_TYPE AS type_id, DIRECTION AS direction,
                    SUMM AS summ, SUMM_OUT_CAP AS summ_out_cap, SUMM_OUT_FUND AS summ_out_fund,
                    SUMM_OUT_INFL AS summ_out_infl, SUMM_OUT_DESTROY AS summ_out_destroy,
                    NAME AS name, DESCR AS descr, DT_CREATE AS dt_create, DT_AMORT_START AS dt_amort_start,
                    AMORT_MONTHS AS amort_months, ID_USER_CREATE AS user_create,
                    RULE_ID AS rule_id, PERIOD_KEY AS period_key, SRC AS src
             FROM base_fund_movements WHERE ID = ? LIMIT 1'
        );
        $st->execute([$id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** @param array<string,mixed> $post @return array<string,mixed> */
    public static function dataFromPost(array $post): array
    {
        $fundId = (int)($post['fund_id'] ?? 0);
        if ($fundId < 1 || !isset(FundsRepository::allRows()[$fundId])) {
            throw new InvalidArgumentException(t('funds.moves.err.fund'));
        }
        if (FundsRepository::isGroup($fundId)) {
            throw new InvalidArgumentException(t('funds.moves.err.fund_group'));
        }
        $typeId = (int)($post['type_id'] ?? 0);
        $dirs = self::typeDirections();
        if (!isset($dirs[$typeId])) {
            throw new InvalidArgumentException(t('funds.moves.err.type'));
        }
        $sum = money_parse((string)($post['summ'] ?? '0'));
        if ($sum <= 0) {
            throw new InvalidArgumentException(t('funds.moves.err.sum'));
        }
        $sumOutCap = money_parse((string)($post['summ_out_cap'] ?? '0'));
        $sumOutFund = money_parse((string)($post['summ_out_fund'] ?? '0'));
        $sumOutInfl = money_parse((string)($post['summ_out_infl'] ?? '0'));
        $sumOutDestroy = money_parse((string)($post['summ_out_destroy'] ?? '0'));
        if ($typeId === self::TYPE_REVAL && $sumOutInfl <= 0) {
            $sumOutInfl = $sum;
        }
        if ($typeId === self::TYPE_DESTROY && $sumOutDestroy <= 0) {
            $sumOutDestroy = $sum;
        }
        $amortStart = trim((string)($post['dt_amort_start'] ?? ''));
        if ($amortStart !== '' && ctype_digit($amortStart)) {
            $dtAmort = (int)$amortStart;
        } else {
            $dtAmort = $amortStart !== '' ? (strtotime($amortStart) ?: time()) : time();
        }
        return [
            'fund_id' => $fundId,
            'type_id' => $typeId,
            'direction' => $dirs[$typeId],
            'summ' => $sum,
            'summ_out_cap' => max(0.0, $sumOutCap),
            'summ_out_fund' => max(0.0, $sumOutFund),
            'summ_out_infl' => max(0.0, $sumOutInfl),
            'summ_out_destroy' => max(0.0, $sumOutDestroy),
            'name' => trim((string)($post['name'] ?? '')),
            'descr' => trim((string)($post['descr'] ?? '')),
            'dt_amort_start' => $dtAmort,
            'amort_months' => (int)($post['amort_months'] ?? 0),
            'dt_create' => time(),
            'user_create' => Auth::userId(),
        ];
    }

    /** @param array<string,mixed> $data */
    public static function create(array $data): int
    {
        $cols = [
            'ID_FUND', 'ID_TYPE', 'DIRECTION', 'SUMM', 'SUMM_OUT_CAP', 'SUMM_OUT_FUND', 'SUMM_OUT_INFL', 'SUMM_OUT_DESTROY',
            'NAME', 'DESCR', 'DT_AMORT_START', 'DT_CREATE', 'ID_USER_CREATE', 'AMORT_MONTHS',
        ];
        $params = [
            $data['fund_id'], $data['type_id'], $data['direction'], $data['summ'],
            $data['summ_out_cap'], $data['summ_out_fund'], $data['summ_out_infl'], $data['summ_out_destroy'],
            $data['name'], $data['descr'], $data['dt_amort_start'], $data['dt_create'], $data['user_create'],
            $data['amort_months'],
        ];
        // Legacy oper schemas: NOT NULL columns without DEFAULT under strict SQL mode.
        $optional = [
            'ID_FUND_TYPE' => (int)(FundsRepository::allRows()[(int)$data['fund_id']]['type'] ?? 0),
            'ID_USER_UPDATE' => 0,
            'DT_AMORT_END' => 0,
            'DT_UPDATE' => 0,
            'VALUE' => 0,
            'RULE_ID' => (int)($data['rule_id'] ?? 0),
            'PERIOD_KEY' => (string)($data['period_key'] ?? ''),
            'SRC' => (int)($data['src'] ?? self::SRC_MANUAL),
        ];
        foreach ($optional as $col => $val) {
            if (Database::columnExists('base_fund_movements', $col)) {
                $cols[] = $col;
                $params[] = $val;
            }
        }
        $st = Database::pdo()->prepare(
            'INSERT INTO base_fund_movements (' . implode(', ', $cols) . ') VALUES ('
            . implode(', ', array_fill(0, count($cols), '?')) . ')'
        );
        $st->execute($params);
        $newId = (int)Database::pdo()->lastInsertId();
        self::announce('create', [
            'id' => $newId,
            'fund_id' => $data['fund_id'],
            'type_id' => $data['type_id'],
            'direction' => $data['direction'],
            'summ' => $data['summ'],
            'src' => (int)($data['src'] ?? self::SRC_MANUAL),
        ]);
        return $newId;
    }

    /** @param array<string,mixed> $data */
    public static function update(int $id, array $data): void
    {
        $st = Database::pdo()->prepare(
            'UPDATE base_fund_movements SET
             ID_FUND = ?, ID_TYPE = ?, DIRECTION = ?, SUMM = ?,
             SUMM_OUT_CAP = ?, SUMM_OUT_FUND = ?, SUMM_OUT_INFL = ?, SUMM_OUT_DESTROY = ?,
             NAME = ?, DESCR = ?, DT_AMORT_START = ?, AMORT_MONTHS = ?,
             ID_USER_UPDATE = ?, DT_UPDATE = ?
             WHERE ID = ?'
        );
        $st->execute([
            $data['fund_id'], $data['type_id'], $data['direction'], $data['summ'],
            $data['summ_out_cap'], $data['summ_out_fund'], $data['summ_out_infl'], $data['summ_out_destroy'],
            $data['name'], $data['descr'], $data['dt_amort_start'], $data['amort_months'],
            Auth::userId(), time(), $id,
        ]);
        $cur = self::find($id);
        self::announce('update', [
            'id' => $id,
            'fund_id' => $data['fund_id'],
            'type_id' => $data['type_id'],
            'direction' => $data['direction'],
            'summ' => $data['summ'],
            'src' => (int)($cur['src'] ?? 0),
        ]);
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
        $gone = [];
        if (self::$quiet < 1) {
            $stSel = Database::pdo()->prepare(
                "SELECT ID AS id, ID_FUND AS fund_id, ID_TYPE AS type_id, DIRECTION AS direction, SUMM AS summ, SRC AS src
                 FROM base_fund_movements WHERE ID IN ($ph)"
            );
            $stSel->execute($ids);
            $gone = $stSel->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $st = Database::pdo()->prepare("DELETE FROM base_fund_movements WHERE ID IN ($ph)");
        $st->execute($ids);
        foreach ($gone as $m) {
            self::announce('delete', $m);
        }
        return $st->rowCount();
    }

    public static function typeLabel(int $type): string
    {
        $key = 'funds.moves.type.' . $type;
        $label = t($key);
        return $label !== $key ? $label : ('#' . $type);
    }
}
