<?php
declare(strict_types=1);

/**
 * Revenue base of the budget. Default (`revenue_source = operating`): confirmed income of operating move types
 * that count in P&L; `rev_articles`: income of the type subtrees of the enabled revenue articles.
 * The value passes through `budget.revenue.base`.
 */
final class BudgetRevenue
{
    public static function sum(int $start, int $end, int $branchId = -1): float
    {
        $src = (string)BudgetSettings::get('revenue_source', ['branch_id' => $branchId]);
        $v = $src === 'rev_articles'
            ? BudgetFact::sumByTypes(self::revTypeIds(), 1, $start, $end, $branchId)
            : self::operating($start, $end, $branchId);
        $payload = EventBus::emit('budget.revenue.base', [
            'from' => $start,
            'to' => $end,
            'branch_id' => $branchId,
            'value' => $v,
            'source' => $src,
        ]);
        if (is_array($payload) && isset($payload['value']) && is_numeric($payload['value'])) {
            return (float)$payload['value'];
        }
        return $v;
    }

    /** Earliest unix time of a revenue move of the branch (0 when there is none). */
    public static function firstDt(int $branchId = -1): int
    {
        if (!BudgetFact::ready()) {
            return 0;
        }
        $src = (string)BudgetSettings::get('revenue_source', ['branch_id' => $branchId]);
        $params = [];
        $where = BudgetFact::whereSql(1, PHP_INT_MAX, $branchId, $params);
        if ($where === null) {
            return 0;
        }
        if ($src === 'rev_articles') {
            $ids = [];
            foreach (self::revTypeIds() as $tid) {
                foreach (BudgetFact::typeSubtree($tid) as $id) {
                    $ids[$id] = $id;
                }
            }
            if ($ids === []) {
                return 0;
            }
            $where .= ' AND m.ID_TYPE IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = array_merge($params, array_values($ids));
            $sql = "SELECT COALESCE(MIN(m.DT), 0) FROM base_account_moves m WHERE $where AND m.DIRECTION > 0";
        } else {
            $sql = "SELECT COALESCE(MIN(m.DT), 0) FROM base_account_moves m
                    INNER JOIN base_account_move_types t ON t.ID = m.ID_TYPE
                    WHERE $where AND m.DIRECTION > 0 AND t.ID_TYPE = 1 AND t.EXCLUDE_PL = 0";
        }
        $st = Database::pdo()->prepare($sql);
        $st->execute($params);
        return (int)$st->fetchColumn();
    }

    private static function operating(int $start, int $end, int $branchId): float
    {
        if (!BudgetFact::ready() || $end <= $start) {
            return 0.0;
        }
        $params = [];
        $where = BudgetFact::whereSql($start, $end, $branchId, $params);
        if ($where === null) {
            return 0.0;
        }
        $st = Database::pdo()->prepare(
            "SELECT COALESCE(SUM(m.SUMM), 0) FROM base_account_moves m
             INNER JOIN base_account_move_types t ON t.ID = m.ID_TYPE
             WHERE $where AND m.DIRECTION > 0 AND t.ID_TYPE = 1 AND t.EXCLUDE_PL = 0"
        );
        $st->execute($params);
        return round((float)$st->fetchColumn(), 2);
    }

    /** @return list<int> move types of the enabled revenue articles */
    private static function revTypeIds(): array
    {
        $out = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            $tid = (int)$a['type_id'];
            if ((string)$a['kind'] === 'rev' && $tid > 0 && !in_array($tid, $out, true)) {
                $out[] = $tid;
            }
        }
        return $out;
    }
}
