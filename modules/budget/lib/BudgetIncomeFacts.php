<?php
declare(strict_types=1);

/**
 * Facts of the income plan (period = calendar month or a week of the plan month, clipped to it with month basis
 * `calendar`), per branch level: dispatches the collectors of
 * the metric registry. Every built-in collector checks its owner module / table and answers
 * `available = false` with zero numbers when it is off. Money facts come from confirmed ledger moves of the
 * branch accounts; operational facts are filtered by the owner table's own ID_BRANCH.
 *
 * Collector context: period_ym, grain (month|week), from / to (Y-m-d, inclusive), start / end (unix, [start, end)),
 * branch_id (-1 = all levels, 0 = network level, >0 = one branch).
 */
final class BudgetIncomeFacts
{
    /** @var array<string,mixed> */
    private static array $memo = [];

    public static function flushCache(): void
    {
        self::$memo = [];
    }

    /**
     * @return array{period_ym:string,grain:string,from:string,to:string,branch_id:int,
     *   metrics:array<string,array{available:bool,amount:float,count:float}>,
     *   bridge:array{cash:float,services:float,certificates_net:float,bonuses_net:float,residual:float,complete:bool,
     *     available:array<string,bool>},
     *   staff:list<array{user_id:int,name:string,status_name:string,shifts:float,amount:float,count:float,metric_id:string}>,
     *   staff_goods:list<array{user_id:int,good_id:int,name:string,amount:float,count:float,metric_id:string}>,
     *   goods:list<array{good_id:int,name:string,amount:float,count:float,metric_id:string}>}
     */
    public static function collectMonth(string $periodYm, int $branchId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            $periodYm = date('Y-m');
        }
        $from = $periodYm . '-01';
        $to = date('Y-m-t', (int)strtotime($from));
        return self::collectRange($periodYm, 'month', $from, $to, $branchId);
    }

    /**
     * Facts of a week of the plan month `$ym` (absent: the month of the week's Thursday). With the `calendar` month
     * basis a border week is clipped to the days inside the month, so its two copies never count a day twice;
     * with `weeks` it is the whole Monday–Sunday week.
     *
     * @return array<string,mixed> same shape as collectMonth()
     */
    public static function collectWeek(string $weekStart, int $branchId = 0, ?string $ym = null): array
    {
        $weekStart = BudgetPeriods::weekStart($weekStart);
        $from = $weekStart;
        $to = date('Y-m-d', (int)strtotime($weekStart . ' +6 days'));
        $thursday = date('Y-m', (int)strtotime($weekStart . ' +3 days'));
        $month = $ym !== null && preg_match('/^\d{4}-\d{2}$/', $ym) ? $ym : $thursday;
        foreach (BudgetPeriods::weeksInMonth($month, BudgetPeriods::basis(null, ['ym' => $month, 'branch_id' => $branchId])) as $w) {
            if ((string)$w['week_start'] === $weekStart) {
                $from = date('Y-m-d', (int)$w['from']);
                $to = date('Y-m-d', (int)$w['to']);
                return self::collectRange($month, 'week', $from, $to, $branchId);
            }
        }
        return self::collectRange($thursday, 'week', $from, $to, $branchId);
    }

    /** @return array<string,mixed> same shape as collectMonth(); $from / $to are inclusive days */
    public static function collectRange(string $periodYm, string $grain, string $from, string $to, int $branchId = 0): array
    {
        $ctx = [
            'period_ym' => $periodYm,
            'grain' => $grain,
            'from' => $from,
            'to' => $to,
            'start' => (int)strtotime($from . ' 00:00:00'),
            'end' => (int)strtotime($to . ' 00:00:00 +1 day'),
            'branch_id' => $branchId,
        ];
        self::$memo = isset(self::$memo['staff_meta']) ? ['staff_meta' => self::$memo['staff_meta']] : [];

        $metrics = [];
        foreach (BudgetIncomeMetrics::catalog() as $m) {
            $metrics[$m['id']] = self::run($m, $ctx);
        }

        $part = static function (string $id) use ($metrics): array {
            $f = $metrics[$id] ?? self::na();
            return [!empty($f['available']), (float)($f['amount'] ?? 0)];
        };
        [$cashOk, $cash] = $part('income_cash');
        [$svcOk, $svc] = $part('services');
        [$certOk, $cert] = $part('certificates_net');
        [$bonusOk, $bonus] = $part('bonuses_net');
        $bridge = [
            'cash' => $cash,
            'services' => $svc,
            'certificates_net' => $cert,
            'bonuses_net' => $bonus,
            'residual' => round($cash - $svc - $cert - $bonus, 2),
            'complete' => $cashOk && $svcOk,
            'available' => [
                'cash' => $cashOk,
                'services' => $svcOk,
                'certificates_net' => $certOk,
                'bonuses_net' => $bonusOk,
            ],
        ];

        // switched-off metrics and line families are not collected at all (byId() / catalog() hold the planned ones)
        $by = BudgetIncomeMetrics::byId();
        $staff = isset($by['staff:*']) ? self::runList($by['staff:*'], $ctx) : [];
        $staffGoods = isset($by['sg:*']) ? self::runList($by['sg:*'], $ctx) : [];

        return [
            'period_ym' => $periodYm,
            'grain' => $grain,
            'from' => $from,
            'to' => $to,
            'branch_id' => $branchId,
            'metrics' => $metrics,
            'bridge' => $bridge,
            'staff' => $staff,
            'staff_goods' => $staffGoods,
            // aggregate goods: unmanaged rollup of the specialist × service facts
            'goods' => isset($by['good:*']) ? self::goodsFromStaffMix($staffGoods) : [],
        ];
    }

    /** @return array{available:bool,amount:float,count:float} */
    public static function na(): array
    {
        return ['available' => false, 'amount' => 0.0, 'count' => 0.0];
    }

    // ---- built-in collectors (registered in BudgetIncomeMetrics) ----

    /** Advertising spend: expense DPS of the marketing articles (FLAG_MKT or kind mkt). */
    public static function adsSpend(array $ctx): array
    {
        if (!BudgetFact::ready()) {
            return self::na();
        }
        $types = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            $tid = (int)($a['type_id'] ?? 0);
            if ($tid > 0 && ((int)($a['flag_mkt'] ?? 0) > 0 || (string)$a['kind'] === 'mkt')) {
                $types[$tid] = $tid;
            }
        }
        $amount = $types === [] ? 0.0 : BudgetFact::sumByTypes(array_values($types), -1, $ctx['start'], $ctx['end'], $ctx['branch_id']);
        return ['available' => true, 'amount' => $amount, 'count' => 0.0];
    }

    /** Income cash: the revenue base of the budget (confirmed DPS, setting `revenue_source`). */
    public static function incomeCash(array $ctx): array
    {
        if (!BudgetFact::ready()) {
            return self::na();
        }
        return ['available' => true, 'amount' => BudgetRevenue::sum($ctx['start'], $ctx['end'], $ctx['branch_id']), 'count' => 0.0];
    }

    /** Inquiries of acquisition; `booked` = those with the «booked» result. */
    public static function leads(array $ctx): array
    {
        if (!ModuleManager::isEnabled('acquisition') || !Database::tableExists('base_calls')) {
            return self::na() + ['booked' => 0.0];
        }
        $params = [$ctx['start'], $ctx['end']];
        $where = 'DT_CALL >= ? AND DT_CALL < ?' . self::branchSql('base_calls', 'ID_BRANCH', $ctx['branch_id'], $params);
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM base_calls WHERE $where");
        $st->execute($params);
        $count = (int)$st->fetchColumn();
        $booked = 0;
        if (class_exists('CallsRepository', false)) {
            $st2 = Database::pdo()->prepare("SELECT COUNT(*) FROM base_calls WHERE $where AND ID_RESULT = ?");
            $st2->execute(array_merge($params, [CallsRepository::RESULT_BOOKED]));
            $booked = (int)$st2->fetchColumn();
        }
        return ['available' => true, 'amount' => 0.0, 'count' => (float)$count, 'booked' => (float)$booked];
    }

    /** Services rendered: sum and number of enabled procedures. */
    public static function services(array $ctx): array
    {
        return self::memo('services', $ctx, static function () use ($ctx): array {
            if (!self::proceduresOn()) {
                return self::na();
            }
            $params = [$ctx['start'], $ctx['end']];
            $where = 'ENABLED > 0 AND DTSTART >= ? AND DTSTART < ?'
                . self::branchSql('base_procedures', 'ID_BRANCH', $ctx['branch_id'], $params);
            $st = Database::pdo()->prepare("SELECT COALESCE(SUM(SUMM), 0), COUNT(*) FROM base_procedures WHERE $where");
            $st->execute($params);
            $row = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
            return ['available' => true, 'amount' => (float)$row[0], 'count' => (float)$row[1]];
        });
    }

    public static function revenueByDir(array $ctx): array
    {
        return self::services($ctx);
    }

    public static function avgCheck(array $ctx): array
    {
        $svc = self::services($ctx);
        if (empty($svc['available'])) {
            return self::na();
        }
        $n = (float)$svc['count'];
        return ['available' => true, 'amount' => $n > 0 ? round((float)$svc['amount'] / $n, 2) : 0.0, 'count' => 0.0];
    }

    /** Specialists who rendered services: sum and distinct operators. */
    public static function staffLoad(array $ctx): array
    {
        if (!self::proceduresOn()) {
            return self::na();
        }
        $params = [$ctx['start'], $ctx['end']];
        $where = 'ENABLED > 0 AND ID_OPERATOR > 0 AND DTSTART >= ? AND DTSTART < ?'
            . self::branchSql('base_procedures', 'ID_BRANCH', $ctx['branch_id'], $params);
        $st = Database::pdo()->prepare("SELECT COALESCE(SUM(SUMM), 0), COUNT(DISTINCT ID_OPERATOR) FROM base_procedures WHERE $where");
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        return ['available' => true, 'amount' => (float)$row[0], 'count' => (float)$row[1]];
    }

    public static function clientsNew(array $ctx): array
    {
        return self::clients($ctx)['new'];
    }

    public static function clientsRebook(array $ctx): array
    {
        return self::clients($ctx)['rebook'];
    }

    public static function clientsRepeat(array $ctx): array
    {
        return self::clients($ctx)['repeat'];
    }

    /** Certificate / abonnement sales: issue credits of the certificates ledger (network level only). */
    public static function programs(array $ctx): array
    {
        if (!ModuleManager::isEnabled('certificates') || !Database::tableExists('base_certificate_ledger')) {
            return self::na();
        }
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(AMOUNT), 0), COUNT(*) FROM base_certificate_ledger
             WHERE DT_CREATE >= ? AND DT_CREATE < ? AND DIRECTION > 0 AND REASON = ?'
        );
        $st->execute([$ctx['start'], $ctx['end'], 'issue']);
        $row = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
        return ['available' => true, 'amount' => (float)$row[0], 'count' => (float)$row[1]];
    }

    /** Net movement of the certificates ledger (issued − redeemed). */
    public static function certificatesNet(array $ctx): array
    {
        if (!ModuleManager::isEnabled('certificates') || !Database::tableExists('base_certificate_ledger')) {
            return self::na();
        }
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(DIRECTION * AMOUNT), 0) FROM base_certificate_ledger WHERE DT_CREATE >= ? AND DT_CREATE < ?'
        );
        $st->execute([$ctx['start'], $ctx['end']]);
        return ['available' => true, 'amount' => (float)$st->fetchColumn(), 'count' => 0.0];
    }

    /** Net movement of the client bonus ledger (accrued − spent). */
    public static function bonusesNet(array $ctx): array
    {
        if (!ModuleManager::isEnabled('bonuses') || !Database::tableExists('base_bonus_moves')) {
            return self::na();
        }
        $st = Database::pdo()->prepare(
            'SELECT COALESCE(SUM(direction * amount), 0) FROM base_bonus_moves WHERE created_at >= ? AND created_at < ?'
        );
        $st->execute([$ctx['start'], $ctx['end']]);
        return ['available' => true, 'amount' => (float)$st->fetchColumn(), 'count' => 0.0];
    }

    /** Booked visits in the calendar (owner: calendar; the id is kept for the plans). */
    public static function cabinetsLoad(array $ctx): array
    {
        if (!ModuleManager::isEnabled('calendar') || !Database::tableExists('base_events')) {
            return self::na();
        }
        $params = [$ctx['start'], $ctx['end']];
        $where = 'DTSTART >= ? AND DTSTART < ?';
        if (Database::columnExists('base_events', 'ENABLED')) {
            $where .= ' AND ENABLED > 0';
        } elseif (Database::columnExists('base_events', 'DELETED')) {
            $where .= ' AND (DELETED = 0 OR DELETED IS NULL)';
        }
        $where .= self::branchSql('base_events', 'ID_BRANCH', $ctx['branch_id'], $params);
        $st = Database::pdo()->prepare("SELECT COUNT(*) FROM base_events WHERE $where");
        $st->execute($params);
        return ['available' => true, 'amount' => 0.0, 'count' => (float)$st->fetchColumn()];
    }

    /**
     * Revenue per specialist (top 50) with shifts of the period.
     *
     * @return list<array{user_id:int,name:string,status_name:string,shifts:float,amount:float,count:float,metric_id:string}>
     */
    public static function staffBreakdown(array $ctx): array
    {
        if (!self::proceduresOn()) {
            return [];
        }
        $params = [$ctx['start'], $ctx['end']];
        $where = 'p.ENABLED > 0 AND p.ID_OPERATOR > 0 AND p.DTSTART >= ? AND p.DTSTART < ?'
            . self::branchSql('base_procedures', 'ID_BRANCH', $ctx['branch_id'], $params, 'p');
        $st = Database::pdo()->prepare(
            "SELECT p.ID_OPERATOR AS user_id, COALESCE(SUM(p.SUMM), 0) AS amount, COUNT(*) AS cnt
             FROM base_procedures p
             WHERE $where
             GROUP BY p.ID_OPERATOR
             ORDER BY amount DESC
             LIMIT 50"
        );
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        if ($rows === []) {
            return [];
        }
        $shifts = self::shiftsByUser($ctx);
        $staffMeta = self::staffMetaMap();
        $out = [];
        foreach ($rows as $row) {
            $uid = (int)$row['user_id'];
            $meta = $staffMeta[$uid] ?? ['name' => '#' . $uid, 'status_name' => ''];
            $out[] = [
                'user_id' => $uid,
                'name' => (string)$meta['name'],
                'status_name' => (string)$meta['status_name'],
                'shifts' => (float)($shifts[$uid] ?? 0),
                'amount' => (float)$row['amount'],
                'count' => (float)$row['cnt'],
                'metric_id' => 'staff:' . $uid,
            ];
        }
        return $out;
    }

    /**
     * Specialist × service mix (fact) for the plan decomposition.
     *
     * @return list<array{user_id:int,good_id:int,name:string,amount:float,count:float,metric_id:string}>
     */
    public static function staffGoodsBreakdown(array $ctx): array
    {
        if (!self::proceduresOn()) {
            return [];
        }
        $join = Database::tableExists('base_products') ? 'LEFT JOIN base_products g ON g.id = p.ID_GOOD' : '';
        $nameCol = $join !== '' ? "COALESCE(g.name, CONCAT('#', p.ID_GOOD))" : "CONCAT('#', p.ID_GOOD)";
        $params = [$ctx['start'], $ctx['end']];
        $where = 'p.ENABLED > 0 AND p.ID_OPERATOR > 0 AND p.ID_GOOD > 0 AND p.DTSTART >= ? AND p.DTSTART < ?'
            . self::branchSql('base_procedures', 'ID_BRANCH', $ctx['branch_id'], $params, 'p');
        $st = Database::pdo()->prepare(
            "SELECT p.ID_OPERATOR AS user_id, p.ID_GOOD AS good_id, $nameCol AS name,
                    COALESCE(SUM(p.SUMM), 0) AS amount, COUNT(*) AS cnt
             FROM base_procedures p
             $join
             WHERE $where
             GROUP BY p.ID_OPERATOR, p.ID_GOOD
             ORDER BY amount DESC
             LIMIT 400"
        );
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $uid = (int)$row['user_id'];
            $gid = (int)$row['good_id'];
            $out[] = [
                'user_id' => $uid,
                'good_id' => $gid,
                'name' => (string)$row['name'],
                'amount' => (float)$row['amount'],
                'count' => (float)$row['cnt'],
                'metric_id' => 'sg:' . $uid . ':' . $gid,
            ];
        }
        return $out;
    }

    /**
     * Services revenue and visit count per direction (procedure type), with the hours the visits took.
     * Direction of a procedure: its own TYPE when set, otherwise the catalog type of its product — the same axis
     * as the P&L by directions. Hours count only procedures whose end is after the start and shorter than 8 hours;
     * `timed` says how many of the visits that was, so a caller can tell when duration is not kept.
     *
     * @return array{available:bool,amount:float,count:float,hours:float,timed:float,
     *   rows:list<array{id:int,name:string,amount:float,count:float,hours:float}>}
     */
    public static function servicesByDirection(string $periodYm, int $branchId = 0): array
    {
        $na = ['available' => false, 'amount' => 0.0, 'count' => 0.0, 'hours' => 0.0, 'timed' => 0.0, 'rows' => []];
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm) || !self::proceduresOn()) {
            return $na;
        }
        $from = $periodYm . '-01';
        $to = date('Y-m-t', (int)strtotime($from));
        $ctx = [
            'start' => (int)strtotime($from . ' 00:00:00'),
            'end' => (int)strtotime($to . ' 00:00:00 +1 day'),
            'branch_id' => $branchId,
        ];
        $hasProducts = Database::tableExists('base_products') && Database::columnExists('base_products', 'type_id');
        $hasTypes = Database::tableExists('base_procedure_types');
        $dirSql = $hasProducts ? 'COALESCE(NULLIF(p.TYPE, 0), g.type_id, 0)' : 'COALESCE(p.TYPE, 0)';
        $join = $hasProducts ? ' LEFT JOIN base_products g ON g.id = p.ID_GOOD' : '';
        if ($hasTypes) {
            $join .= ' LEFT JOIN base_procedure_types t ON t.ID = ' . $dirSql;
        }
        $nameSql = $hasTypes ? "COALESCE(NULLIF(t.TYPE, ''), '')" : "''";
        $hourSql = 'CASE WHEN p.DTEND > p.DTSTART AND p.DTEND - p.DTSTART < 28800 THEN p.DTEND - p.DTSTART ELSE 0 END';
        $timedSql = 'CASE WHEN p.DTEND > p.DTSTART AND p.DTEND - p.DTSTART < 28800 THEN 1 ELSE 0 END';
        $params = [$ctx['start'], $ctx['end']];
        $where = 'p.ENABLED > 0 AND p.DTSTART >= ? AND p.DTSTART < ?'
            . self::branchSql('base_procedures', 'ID_BRANCH', $branchId, $params, 'p');
        $st = Database::pdo()->prepare(
            "SELECT {$dirSql} AS dir_id, {$nameSql} AS dir_name,
                    COALESCE(SUM(p.SUMM), 0) AS amount, COUNT(*) AS cnt,
                    COALESCE(SUM({$hourSql}), 0) AS secs, COALESCE(SUM({$timedSql}), 0) AS timed
             FROM base_procedures p{$join}
             WHERE {$where}
             GROUP BY dir_id, dir_name
             ORDER BY amount DESC"
        );
        $st->execute($params);
        $rows = [];
        $amount = 0.0;
        $count = 0.0;
        $hours = 0.0;
        $timed = 0.0;
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $id = (int)$r['dir_id'];
            $name = trim((string)$r['dir_name']);
            $h = round(((float)$r['secs']) / 3600.0, 2);
            $rows[] = [
                'id' => $id,
                'name' => $name !== '' ? $name : ('#' . $id),
                'amount' => round((float)$r['amount'], 2),
                'count' => (float)$r['cnt'],
                'hours' => $h,
            ];
            $amount += (float)$r['amount'];
            $count += (float)$r['cnt'];
            $hours += $h;
            $timed += (float)$r['timed'];
        }
        return [
            'available' => true,
            'amount' => round($amount, 2),
            'count' => $count,
            'hours' => round($hours, 2),
            'timed' => $timed,
            'rows' => $rows,
        ];
    }

    /**
     * Specialist load: visit hours over the hours the shifts of the period could give.
     * `base_workweeks` has no shift length, so `$hoursPerShift` (default 8) turns a shift into hours.
     * `load_pct` is null when there are no shifts. `hours_reliable` is false when fewer than half the visits
     * carry a usable duration — the load is then not a fact to plan from.
     *
     * @return array{available:bool,visit_hours:float,visits:float,timed:float,shifts:float,capacity_hours:float,
     *   load_pct:?float,hours_reliable:bool,hours_per_shift:float}
     */
    public static function staffLoadPct(string $periodYm, int $branchId = 0, float $hoursPerShift = 8.0): array
    {
        $hoursPerShift = $hoursPerShift > 0 ? $hoursPerShift : 8.0;
        $empty = [
            'available' => false, 'visit_hours' => 0.0, 'visits' => 0.0, 'timed' => 0.0, 'shifts' => 0.0,
            'capacity_hours' => 0.0, 'load_pct' => null, 'hours_reliable' => false, 'hours_per_shift' => $hoursPerShift,
        ];
        $dir = self::servicesByDirection($periodYm, $branchId);
        if (empty($dir['available'])) {
            return $empty;
        }
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return $empty;
        }
        $from = $periodYm . '-01';
        $ctx = [
            'start' => (int)strtotime($from . ' 00:00:00'),
            'end' => (int)strtotime(date('Y-m-t', (int)strtotime($from)) . ' 00:00:00 +1 day'),
            'branch_id' => $branchId,
        ];
        $shifts = 0.0;
        foreach (self::shiftsByUser($ctx) as $n) {
            $shifts += (float)$n;
        }
        $capacity = round($shifts * $hoursPerShift, 2);
        $visits = (float)$dir['count'];
        $timed = (float)$dir['timed'];
        return [
            'available' => true,
            'visit_hours' => (float)$dir['hours'],
            'visits' => $visits,
            'timed' => $timed,
            'shifts' => $shifts,
            'capacity_hours' => $capacity,
            'load_pct' => $capacity > 0 ? round(100.0 * (float)$dir['hours'] / $capacity, 1) : null,
            'hours_reliable' => $visits > 0 && $timed >= 0.5 * $visits,
            'hours_per_shift' => $hoursPerShift,
        ];
    }

    // ---- internals ----

    /**
     * @param array<string,mixed> $m registry entry
     * @param array<string,mixed> $ctx
     * @return array{available:bool,amount:float,count:float}
     */
    private static function run(array $m, array $ctx): array
    {
        if (!$m['active'] || $m['collector'] === null || (!$m['branch_scoped'] && (int)$ctx['branch_id'] > 0)) {
            return self::na();
        }
        try {
            $r = call_user_func($m['collector'], $ctx);
        } catch (Throwable $e) {
            return self::na();
        }
        if (!is_array($r)) {
            return self::na();
        }
        $r['available'] = !empty($r['available']);
        $r['amount'] = is_numeric($r['amount'] ?? null) ? (float)$r['amount'] : 0.0;
        $r['count'] = is_numeric($r['count'] ?? null) ? (float)$r['count'] : 0.0;
        return $r;
    }

    /**
     * @param array<string,mixed> $m family entry
     * @param array<string,mixed> $ctx
     * @return list<array<string,mixed>>
     */
    private static function runList(array $m, array $ctx): array
    {
        if (!$m['active'] || $m['collector'] === null || (!$m['branch_scoped'] && (int)$ctx['branch_id'] > 0)) {
            return [];
        }
        try {
            $r = call_user_func($m['collector'], $ctx);
        } catch (Throwable $e) {
            return [];
        }
        return is_array($r) ? array_values(array_filter($r, 'is_array')) : [];
    }

    /**
     * Clients with a visit in the period, split in one pass: new (no earlier visit anywhere in the network),
     * repeat (had one), rebook (≥ 2 visits in the period). `new` and `repeat` also carry `visits`: the visits those
     * clients made in the period.
     *
     * @return array{new:array,rebook:array,repeat:array}
     */
    private static function clients(array $ctx): array
    {
        return self::memo('clients', $ctx, static function () use ($ctx): array {
            $na = self::na();
            if (!self::proceduresOn() || !Database::columnExists('base_procedures', 'ID_USER')) {
                return ['new' => $na, 'rebook' => $na, 'repeat' => $na];
            }
            $pdo = Database::pdo();
            $params = [$ctx['start'], $ctx['end']];
            $where = 'ENABLED > 0 AND ID_USER > 0 AND DTSTART >= ? AND DTSTART < ?'
                . self::branchSql('base_procedures', 'ID_BRANCH', $ctx['branch_id'], $params);
            $st = $pdo->prepare("SELECT ID_USER, COUNT(*) AS c FROM base_procedures WHERE $where GROUP BY ID_USER");
            $st->execute($params);
            $visits = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                $visits[(int)$r['ID_USER']] = (int)$r['c'];
            }
            $zero = ['available' => true, 'amount' => 0.0, 'count' => 0.0, 'visits' => 0.0];
            if ($visits === []) {
                return ['new' => $zero, 'rebook' => $zero, 'repeat' => $zero];
            }
            $returning = [];
            foreach (array_chunk(array_keys($visits), 500) as $chunk) {
                $stPrev = $pdo->prepare(
                    'SELECT DISTINCT ID_USER FROM base_procedures
                     WHERE ENABLED > 0 AND DTSTART < ? AND ID_USER IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')'
                );
                $stPrev->execute(array_merge([$ctx['start']], $chunk));
                foreach ($stPrev->fetchAll(PDO::FETCH_COLUMN) ?: [] as $uid) {
                    $returning[(int)$uid] = true;
                }
            }
            $repeat = count($returning);
            $repeatVisits = array_sum(array_intersect_key($visits, $returning));
            $rebook = 0;
            foreach ($visits as $c) {
                if ($c >= 2) {
                    $rebook++;
                }
            }
            return [
                'new' => ['available' => true, 'amount' => 0.0, 'count' => (float)(count($visits) - $repeat),
                    'visits' => (float)(array_sum($visits) - $repeatVisits)],
                'rebook' => ['available' => true, 'amount' => 0.0, 'count' => (float)$rebook],
                'repeat' => ['available' => true, 'amount' => 0.0, 'count' => (float)$repeat, 'visits' => (float)$repeatVisits],
            ];
        });
    }

    /**
     * @param list<array<string,mixed>> $staffGoods
     * @return list<array{good_id:int,name:string,amount:float,count:float,metric_id:string}>
     */
    private static function goodsFromStaffMix(array $staffGoods): array
    {
        $agg = [];
        foreach ($staffGoods as $row) {
            $gid = (int)($row['good_id'] ?? 0);
            if ($gid < 1) {
                continue;
            }
            if (!isset($agg[$gid])) {
                $agg[$gid] = [
                    'good_id' => $gid,
                    'name' => (string)($row['name'] ?? ('#' . $gid)),
                    'amount' => 0.0,
                    'count' => 0.0,
                    'metric_id' => 'good:' . $gid,
                ];
            }
            $agg[$gid]['amount'] += (float)($row['amount'] ?? 0);
            $agg[$gid]['count'] += (float)($row['count'] ?? 0);
            if ($agg[$gid]['name'] === '' || $agg[$gid]['name'] === ('#' . $gid)) {
                $agg[$gid]['name'] = (string)($row['name'] ?? $agg[$gid]['name']);
            }
        }
        $out = array_values($agg);
        usort($out, static fn(array $a, array $b): int => $b['amount'] <=> $a['amount']);
        return $out;
    }

    /** @return array<int,float> user id => shifts in the period (workweeks of the branch) */
    private static function shiftsByUser(array $ctx): array
    {
        if (!ModuleManager::isEnabled('workweeks') || !class_exists('WorkweeksRepository', false)) {
            return [];
        }
        $branch = (int)$ctx['branch_id'] > 0 && BudgetBranch::isActive() ? (int)$ctx['branch_id'] : null;
        $out = [];
        foreach (WorkweeksRepository::listForDayRange($ctx['start'], $ctx['end'], $branch) as $shifts) {
            foreach (is_array($shifts) ? $shifts : [] as $sh) {
                $uid = is_array($sh) ? (int)($sh['id_operator'] ?? $sh['ID_OPERATOR'] ?? 0) : 0;
                if ($uid > 0) {
                    $out[$uid] = ($out[$uid] ?? 0.0) + 1.0;
                }
            }
        }
        return $out;
    }

    /** @return array<int,array{name:string,status_name:string}> */
    private static function staffMetaMap(): array
    {
        if (isset(self::$memo['staff_meta'])) {
            return self::$memo['staff_meta'];
        }
        $out = [];
        if (class_exists('UsersRepository')) {
            foreach (UsersRepository::listEnabledStaff() as $u) {
                $out[(int)$u['id']] = [
                    'name' => (string)($u['name'] !== '' ? $u['name'] : $u['login']),
                    'status_name' => (string)($u['status_name'] ?? ''),
                ];
            }
        }
        self::$memo['staff_meta'] = $out;
        return $out;
    }

    private static function proceduresOn(): bool
    {
        return ModuleManager::isEnabled('procedures') && Database::tableExists('base_procedures');
    }

    /**
     * ` AND {alias.}col = ?` for a branch level when branches are active and the table has the column;
     * '' for all levels or when the owner table has no branch.
     *
     * @param list<mixed> $params
     */
    private static function branchSql(string $table, string $col, int $branchId, array &$params, string $alias = ''): string
    {
        if ($branchId < 0 || !BudgetBranch::isActive() || !Database::columnExists($table, $col)) {
            return '';
        }
        $params[] = $branchId;
        return ' AND ' . ($alias !== '' ? $alias . '.' : '') . $col . ' = ?';
    }

    /**
     * @param array<string,mixed> $ctx
     * @param callable():array<string,mixed> $fn
     * @return array<string,mixed>
     */
    private static function memo(string $key, array $ctx, callable $fn): array
    {
        $k = $key . '|' . $ctx['start'] . '|' . $ctx['end'] . '|' . $ctx['branch_id'];
        if (!isset(self::$memo[$k])) {
            if (count(self::$memo) > 400) {
                self::$memo = [];
            }
            self::$memo[$k] = $fn();
        }
        return self::$memo[$k];
    }
}
