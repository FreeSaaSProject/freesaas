<?php
declare(strict_types=1);

/**
 * Money facts from the ledger (base_account_moves): confirmed, not deleted, not the mirrored half of a transfer,
 * scoped to a branch through its accounts. Periods are unix [start, end).
 */
final class BudgetFact
{
    /** @var array<string,list<int>> */
    private static array $subtreeCache = [];

    /** @var array<int,list<int>>|null parent id => child ids */
    private static ?array $children = null;

    /** @var array<string,array{in:array<int,float>,out:array<int,float>}> */
    private static array $periodCache = [];

    public static function ready(): bool
    {
        return Database::tableExists('base_account_moves') && Database::tableExists('base_account_move_types');
    }

    /** Drop per-request caches (after writing moves in the same request). */
    public static function flushCache(): void
    {
        self::$subtreeCache = [];
        self::$children = null;
        self::$periodCache = [];
    }

    /**
     * The type and its descendants (setting `type_rollup`: subtree = all levels, one_level = direct children).
     *
     * @return list<int>
     */
    public static function typeSubtree(int $typeId): array
    {
        if ($typeId < 1) {
            return [];
        }
        $mode = (string)BudgetSettings::get('type_rollup');
        $key = $mode . ':' . $typeId;
        if (isset(self::$subtreeCache[$key])) {
            return self::$subtreeCache[$key];
        }
        $children = self::childrenMap();
        $out = [$typeId];
        if ($mode === 'one_level') {
            foreach ($children[$typeId] ?? [] as $c) {
                if (!in_array($c, $out, true)) {
                    $out[] = $c;
                }
            }
        } else {
            $seen = [$typeId => true];
            $queue = [$typeId];
            while ($queue !== []) {
                $cur = array_shift($queue);
                foreach ($children[$cur] ?? [] as $c) {
                    if (!isset($seen[$c])) {
                        $seen[$c] = true;
                        $out[] = $c;
                        $queue[] = $c;
                    }
                }
            }
        }
        self::$subtreeCache[$key] = $out;
        return $out;
    }

    /**
     * Expense per exact move type (positive sums, no rollup).
     *
     * @return array<int,float>
     */
    public static function spendByType(int $start, int $end, int $branchId = -1): array
    {
        return self::byType($start, $end, $branchId)['out'];
    }

    /** @param list<int>|array<int,int> $typeIds $direction 1 = income, -1 = expense */
    public static function sumByTypes(array $typeIds, int $direction, int $start, int $end, int $branchId = -1): float
    {
        $set = [];
        foreach ($typeIds as $tid) {
            foreach (self::typeSubtree((int)$tid) as $id) {
                $set[$id] = true;
            }
        }
        if ($set === []) {
            return 0.0;
        }
        $sums = self::byType($start, $end, $branchId)[$direction > 0 ? 'in' : 'out'];
        $total = 0.0;
        foreach (array_keys($set) as $id) {
            $total += $sums[$id] ?? 0.0;
        }
        return round($total, 2);
    }

    /**
     * Fact per article: expense of the article type subtree (revenue articles: income). No type → 0.
     *
     * @param list<array<string,mixed>>|array<int,array<string,mixed>> $articles rows of BudgetArticlesRepository
     * @return array<int,float>
     */
    public static function byArticle(array $articles, int $start, int $end, int $branchId = -1): array
    {
        $sums = self::byType($start, $end, $branchId);
        $out = [];
        foreach ($articles as $a) {
            $aid = (int)($a['id'] ?? 0);
            if ($aid < 1) {
                continue;
            }
            $bucket = (string)($a['kind'] ?? '') === 'rev' ? $sums['in'] : $sums['out'];
            $total = 0.0;
            foreach (self::typeSubtree((int)($a['type_id'] ?? 0)) as $tid) {
                $total += $bucket[$tid] ?? 0.0;
            }
            $out[$aid] = round($total, 2);
        }
        return $out;
    }

    /**
     * Operating expenses of the period (confirmed DPS, direction < 0, move type `ID_TYPE = 1 AND EXCLUDE_PL = 0` —
     * the same notion as the `operating` revenue source) that no enabled non-revenue article covers, i.e. whose
     * type is outside the type subtree of every such article. Sum per exact move type, positive numbers.
     *
     * @return array<int,float>
     */
    public static function unallocatedByType(int $start, int $end, int $branchId = -1): array
    {
        if (!self::ready() || $end <= $start) {
            return [];
        }
        $params = [];
        $where = self::whereSql($start, $end, $branchId, $params);
        if ($where === null) {
            return [];
        }
        $st = Database::pdo()->prepare(
            "SELECT m.ID_TYPE AS tid, COALESCE(SUM(m.SUMM), 0) AS sm
             FROM base_account_moves m
             INNER JOIN base_account_move_types t ON t.ID = m.ID_TYPE
             WHERE $where AND m.DIRECTION < 0 AND t.ID_TYPE = 1 AND t.EXCLUDE_PL = 0
             GROUP BY m.ID_TYPE"
        );
        $st->execute($params);
        $bound = array_flip(self::boundExpenseTypeIds());
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $tid = (int)$r['tid'];
            $sum = round((float)$r['sm'], 2);
            if (!isset($bound[$tid]) && abs($sum) >= 0.005) {
                $out[$tid] = $sum;
            }
        }
        return $out;
    }

    /** Σ of unallocatedByType(). */
    public static function unallocated(int $start, int $end, int $branchId = -1): float
    {
        return round(array_sum(self::unallocatedByType($start, $end, $branchId)), 2);
    }

    /**
     * Move types covered by an enabled non-revenue article (each type with its subtree per `type_rollup`).
     *
     * @return list<int>
     */
    public static function boundExpenseTypeIds(): array
    {
        $set = [];
        if (BudgetArticlesRepository::tableReady()) {
            foreach (BudgetArticlesRepository::listAll(true) as $a) {
                if ((string)$a['kind'] === 'rev') {
                    continue;
                }
                foreach (self::typeSubtree((int)($a['type_id'] ?? 0)) as $id) {
                    $set[$id] = $id;
                }
            }
        }
        return array_values($set);
    }

    /**
     * WHERE fragment for confirmed moves of a branch in a period, or null when the branch has no accounts.
     *
     * @param list<mixed> $params filled with bound values
     */
    public static function whereSql(int $start, int $end, int $branchId, array &$params, string $alias = 'm'): ?string
    {
        $where = "$alias.DELETED = 0 AND $alias.ID_MOVEMENT_LINKED = 0 AND $alias.DT >= ? AND $alias.DT < ?";
        $params = [$start, $end];
        if (Database::columnExists('base_account_moves', 'UNCONFIRMED')) {
            $where .= " AND $alias.UNCONFIRMED = 0";
        }
        $accounts = BudgetBranch::accountIds($branchId);
        if ($accounts !== null) {
            if ($accounts === []) {
                return null;
            }
            $where .= " AND $alias.ID_ACCOUNT IN (" . implode(',', array_fill(0, count($accounts), '?')) . ')';
            foreach ($accounts as $id) {
                $params[] = $id;
            }
        }
        return $where;
    }

    /** @return array{in:array<int,float>,out:array<int,float>} */
    private static function byType(int $start, int $end, int $branchId): array
    {
        $key = $start . ':' . $end . ':' . $branchId;
        if (isset(self::$periodCache[$key])) {
            return self::$periodCache[$key];
        }
        $out = ['in' => [], 'out' => []];
        $params = [];
        $where = self::ready() && $end > $start ? self::whereSql($start, $end, $branchId, $params) : null;
        if ($where !== null) {
            $st = Database::pdo()->prepare(
                "SELECT m.ID_TYPE AS tid, CASE WHEN m.DIRECTION > 0 THEN 1 ELSE 0 END AS inc, COALESCE(SUM(m.SUMM), 0) AS sm
                 FROM base_account_moves m
                 WHERE $where AND m.DIRECTION <> 0
                 GROUP BY m.ID_TYPE, inc"
            );
            $st->execute($params);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $out[(int)$r['inc'] === 1 ? 'in' : 'out'][(int)$r['tid']] = (float)$r['sm'];
            }
        }
        if (count(self::$periodCache) > 500) {
            self::$periodCache = [];
        }
        self::$periodCache[$key] = $out;
        return $out;
    }

    /** @return array<int,list<int>> */
    private static function childrenMap(): array
    {
        if (self::$children !== null) {
            return self::$children;
        }
        self::$children = [];
        if (!Database::tableExists('base_account_move_types')) {
            return self::$children;
        }
        foreach (Database::pdo()->query('SELECT ID, PID FROM base_account_move_types')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $pid = (int)$r['PID'];
            $id = (int)$r['ID'];
            if ($pid > 0 && $pid !== $id) {
                self::$children[$pid][] = $id;
            }
        }
        return self::$children;
    }
}
