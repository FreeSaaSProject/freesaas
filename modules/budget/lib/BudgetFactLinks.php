<?php
declare(strict_types=1);

/**
 * Links from a fact number to the records behind it: the DPS of an article (type, direction, dates), the
 * procedures of a specialist / service, the inquiries of acquisition, the certificate sales. Every builder returns
 * '' when the target module is off or the user may not open it, so a view prints the plain number then.
 */
final class BudgetFactLinks
{
    /** @var list<int>|null */
    private static ?array $operatingTypes = null;

    private static function isDate(string $v): bool
    {
        return (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
    }

    private static function can(string $module, string $permission): bool
    {
        return ModuleManager::isEnabled($module) && Auth::can($permission);
    }

    /** @param array<string,string|int> $q */
    private static function url(string $path, array $q): string
    {
        foreach ($q as $k => $v) {
            if ($v === '' || $v === 0 || $v === '0') {
                unset($q[$k]);
            }
        }
        return $path . ($q !== [] ? '?' . http_build_query($q) : '');
    }

    /**
     * Expands DPS types to the same set the fact sums (type + descendants per setting `type_rollup`).
     *
     * @param list<int> $typeIds
     * @return list<int>
     */
    private static function expand(array $typeIds): array
    {
        $out = [];
        foreach ($typeIds as $tid) {
            $tid = (int)$tid;
            if ($tid < 1) {
                continue;
            }
            foreach (BudgetFact::typeSubtree($tid) as $sub) {
                $out[(int)$sub] = (int)$sub;
            }
        }
        return array_values($out);
    }

    /**
     * DPS type ids of the given budget articles (each with its descendants).
     *
     * @param list<int> $articleIds
     * @return list<int>
     */
    public static function typeIds(array $articleIds): array
    {
        $want = array_flip(array_map('intval', $articleIds));
        $out = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            $tid = (int)($a['type_id'] ?? 0);
            if ($tid > 0 && isset($want[(int)$a['id']])) {
                $out[$tid] = $tid;
            }
        }
        return self::expand(array_values($out));
    }

    /** @return list<int> DPS types of the revenue articles (with descendants) */
    public static function revenueTypeIds(): array
    {
        $out = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            if ((string)$a['kind'] === 'rev' && (int)($a['type_id'] ?? 0) > 0) {
                $out[(int)$a['type_id']] = (int)$a['type_id'];
            }
        }
        return self::expand(array_values($out));
    }

    /** @return list<int> DPS types of the marketing article(s) — the advertising spend (flag or kind, not a code) */
    public static function adsTypeIds(): array
    {
        $out = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            if (((int)($a['flag_mkt'] ?? 0) > 0 || (string)$a['kind'] === 'mkt') && (int)($a['type_id'] ?? 0) > 0) {
                $out[(int)$a['type_id']] = (int)$a['type_id'];
            }
        }
        return self::expand(array_values($out));
    }

    /**
     * Operating income types (the ones BudgetRevenue sums in `operating` mode): kind «income of the business»
     * and not excluded from the P&L. Empty when there are too many to put in a URL (the link then shows every income).
     *
     * @return list<int>
     */
    private static function operatingTypeIds(): array
    {
        if (self::$operatingTypes !== null) {
            return self::$operatingTypes;
        }
        $out = [];
        try {
            if (Database::tableExists('base_account_move_types')) {
                $q = Database::pdo()->query('SELECT ID FROM base_account_move_types WHERE ID_TYPE = 1 AND EXCLUDE_PL = 0');
                foreach ($q->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
                    $out[] = (int)$id;
                }
            }
        } catch (Throwable $e) {
            $out = [];
        }
        if (count($out) > 60) {
            $out = [];
        }
        self::$operatingTypes = $out;
        return $out;
    }

    /**
     * DPS of some types in a period: `$direction` 1 income / -1 expense. No types = every type of that direction.
     *
     * @param list<int> $typeIds
     */
    public static function ledger(array $typeIds, int $direction, string $from, string $to): string
    {
        if (!self::can('ledger', 'ledger.view') || !self::isDate($from) || !self::isDate($to)) {
            return '';
        }
        return self::url('/ledger/moves', [
            'type_ids' => implode(',', array_map('intval', $typeIds)),
            'direction' => $direction > 0 ? 1 : -1,
            'date_from' => $from,
            'date_to' => $to,
        ]);
    }

    /**
     * The expense DPS of the «unallocated» row in a period: exactly the move types that carry its fact (no types in
     * the URL when there are too many — the link then lists every expense). The ledger list follows the branch
     * selected for the session.
     */
    public static function unallocated(string $from, string $to, int $branchId = BudgetBranch::ALL): string
    {
        if (!self::isDate($from) || !self::isDate($to)) {
            return '';
        }
        $types = array_keys(BudgetFact::unallocatedByType((int)strtotime($from . ' 00:00:00'), (int)strtotime($to . ' 00:00:00 +1 day'), $branchId));
        if (count($types) > 60) {
            $types = [];
        }
        return self::ledger(array_map('intval', $types), -1, $from, $to);
    }

    /**
     * The DPS behind a cell of the plan/fact sheet: an article, a group of articles (a total row) or the revenue.
     * `$rowType` is the sheet row type: `revenue`, `article`, `total`; anything else has no records behind it.
     *
     * @param list<int> $articleIds
     */
    public static function sheetCell(string $rowType, array $articleIds, string $from, string $to): string
    {
        if ($rowType === 'revenue') {
            // the same types that make the revenue fact
            if (BudgetSettings::get('revenue_source') === 'rev_articles') {
                $types = self::revenueTypeIds();
            } else {
                $types = self::operatingTypeIds();
            }
            return self::ledger($types, 1, $from, $to);
        }
        if ($rowType !== 'article' && $rowType !== 'total') {
            return '';
        }
        $types = self::typeIds($articleIds);
        if ($types === []) {
            return '';
        }
        // a revenue article is an income, every other one an expense
        $direction = -1;
        if (count($articleIds) === 1) {
            $a = BudgetArticlesRepository::find((int)$articleIds[0]);
            if ($a !== null && (string)$a['kind'] === 'rev') {
                $direction = 1;
            }
        }
        return self::ledger($types, $direction, $from, $to);
    }

    /** Procedures of the period; optionally of one specialist and / or service. */
    public static function procedures(string $from, string $to, int $operatorId = 0, int $goodId = 0): string
    {
        if (!self::can('procedures', 'procedures.view') || !self::isDate($from) || !self::isDate($to)) {
            return '';
        }
        return self::url('/procedures', [
            'date_from' => $from,
            'date_to' => $to,
            'enabled' => '1',
            'id_operator' => $operatorId,
            'id_good' => $goodId,
        ]);
    }

    /** Inquiries / calls of acquisition in the period. */
    public static function calls(string $from, string $to, int $resultId = -1): string
    {
        if (!self::can('acquisition', 'acquisition.view') || !self::isDate($from) || !self::isDate($to)) {
            return '';
        }
        return self::url('/acquisition/calls', [
            'date_from' => $from,
            'date_to' => $to,
            'result' => $resultId >= 0 ? (string)$resultId : '',
        ]);
    }

    /** Certificate ledger rows (sales = reason issue) in the period. */
    public static function certificates(string $from, string $to, string $reason = 'issue'): string
    {
        if (!self::can('certificates', 'certificates.ledger') || !self::isDate($from) || !self::isDate($to)) {
            return '';
        }
        return self::url('/certificates/ledger', ['date_from' => $from, 'date_to' => $to, 'reason' => $reason]);
    }

    /**
     * Link of the fact of an income metric (or a line family member) in a period, '' when there is no place to
     * see the records. The registry entry gives the default; `budget.fact.links` lets the owner module replace it.
     */
    public static function metric(string $metricId, string $from, string $to, int $branchId = 0): string
    {
        $href = '';
        $m = BudgetIncomeMetrics::match($metricId);
        if ($m !== null && $m['active'] && $m['link'] !== null && self::isDate($from) && self::isDate($to)) {
            try {
                $href = (string)call_user_func($m['link'], $metricId, $from, $to, $branchId);
            } catch (Throwable $e) {
                $href = '';
            }
        }
        $payload = EventBus::emit('budget.fact.links', [
            'metric' => $metricId,
            'period' => ['from' => $from, 'to' => $to],
            'branch_id' => $branchId,
            'href' => $href,
        ]);
        return is_array($payload) ? (string)($payload['href'] ?? $href) : $href;
    }

    /** Link of any income-plan line (`staff:UID`, `sg:UID:GID`, `good:GID` or a metric id) in a period. */
    public static function forLine(string $metricId, string $from, string $to, int $branchId = 0): string
    {
        return self::metric(trim($metricId), $from, $to, $branchId);
    }
}
