<?php
declare(strict_types=1);

/**
 * Branch readiness: which records are still "not assigned" (ID_BRANCH = 0) and one-shot attach.
 *
 * Required scopes (shift, visit, order, procedure, table, resource, cabinet) must belong to a branch
 * once the module is active. Shared scopes (stocks, accounts, site hosts, calls) may legitimately stay 0.
 */
final class BranchesReadiness
{
    private const CACHE_KEY = 'branches_readiness_cache';
    private const CACHE_TTL = 120;

    /**
     * @return array<string,array{table:string,label:string,required:bool,module:string}>
     */
    public static function scopes(): array
    {
        return [
            'workweeks' => ['table' => 'base_workweeks', 'label' => 'branches.ready.scope.workweeks', 'required' => true, 'module' => 'workweeks'],
            'events' => ['table' => 'base_events', 'label' => 'branches.ready.scope.events', 'required' => true, 'module' => 'calendar'],
            'procedures' => ['table' => 'base_procedures', 'label' => 'branches.ready.scope.procedures', 'required' => true, 'module' => 'procedures'],
            'orders' => ['table' => 'base_orders', 'label' => 'branches.ready.scope.orders', 'required' => true, 'module' => 'orders'],
            'tables' => ['table' => 'base_tables', 'label' => 'branches.ready.scope.tables', 'required' => true, 'module' => 'tables'],
            'resources' => ['table' => 'base_resources', 'label' => 'branches.ready.scope.resources', 'required' => true, 'module' => 'resources'],
            'cabinets' => ['table' => 'base_cabinets', 'label' => 'branches.ready.scope.cabinets', 'required' => true, 'module' => 'cabinets'],
            'stocks' => ['table' => 'base_stocks', 'label' => 'branches.ready.scope.stocks', 'required' => false, 'module' => 'stocks'],
            'accounts' => ['table' => 'base_accounts', 'label' => 'branches.ready.scope.accounts', 'required' => false, 'module' => 'ledger'],
            'site_hosts' => ['table' => 'base_site_hosts', 'label' => 'branches.ready.scope.site_hosts', 'required' => false, 'module' => 'sites'],
            'calls' => ['table' => 'base_calls', 'label' => 'branches.ready.scope.calls', 'required' => false, 'module' => 'acquisition'],
        ];
    }

    /**
     * @return list<array{key:string,table:string,label:string,required:bool,total:int,unassigned:int}>
     */
    public static function report(): array
    {
        $out = [];
        foreach (self::scopes() as $key => $def) {
            $table = $def['table'];
            if (!BranchesSchema::hasBranchColumn($table)) {
                continue;
            }
            $total = (int)Database::pdo()->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
            $unassigned = (int)Database::pdo()->query('SELECT COUNT(*) FROM `' . $table . '` WHERE ID_BRANCH = 0')->fetchColumn();
            $out[] = [
                'key' => $key,
                'table' => $table,
                'label' => $def['label'],
                'required' => $def['required'],
                'total' => $total,
                'unassigned' => $unassigned,
            ];
        }
        return $out;
    }

    /**
     * Staff with shifts but without any branch access (and no network role).
     *
     * @return list<array{id:int,name:string}>
     */
    public static function operatorsWithoutBranches(): array
    {
        if (!BranchesSchema::hasBranchColumn('base_workweeks') || !Database::tableExists('base_workweeks')) {
            return [];
        }
        $ids = Database::pdo()->query('SELECT DISTINCT ID_OPERATOR FROM base_workweeks WHERE ID_OPERATOR > 0')
            ->fetchAll(PDO::FETCH_COLUMN) ?: [];
        if ($ids === []) {
            return [];
        }
        $names = [];
        if (class_exists('UsersRepository', false)) {
            foreach (UsersRepository::listEnabledStaff() as $u) {
                $names[(int)$u['id']] = (string)$u['name'];
            }
        }
        $out = [];
        foreach ($ids as $rawId) {
            $id = (int)$rawId;
            if (!isset($names[$id])) {
                continue; // disabled / unknown staff
            }
            if (BranchContext::hasNetworkAccess($id)) {
                continue;
            }
            if (StaffBranchesRepository::branchIdsForUser($id) === []) {
                $out[] = ['id' => $id, 'name' => $names[$id]];
            }
        }
        return $out;
    }

    /** Required-scope unassigned total (cached briefly in session — used for the system badge). */
    public static function requiredUnassignedCount(): int
    {
        $now = time();
        $cached = $_SESSION[self::CACHE_KEY] ?? null;
        if (is_array($cached) && ($now - (int)($cached['at'] ?? 0)) < self::CACHE_TTL) {
            return (int)$cached['n'];
        }
        $n = 0;
        foreach (self::scopes() as $def) {
            if (!$def['required'] || !BranchesSchema::hasBranchColumn($def['table'])) {
                continue;
            }
            $n += (int)Database::pdo()->query('SELECT COUNT(*) FROM `' . $def['table'] . '` WHERE ID_BRANCH = 0')->fetchColumn();
        }
        $_SESSION[self::CACHE_KEY] = ['at' => $now, 'n' => $n];
        return $n;
    }

    public static function clearCache(): void
    {
        unset($_SESSION[self::CACHE_KEY]);
    }

    /**
     * @return list<string> scope keys whose table has the branch column
     */
    public static function availableScopes(bool $requiredOnly = false): array
    {
        $out = [];
        foreach (self::scopes() as $key => $def) {
            if ($requiredOnly && !$def['required']) {
                continue;
            }
            if (BranchesSchema::hasBranchColumn($def['table'])) {
                $out[] = $key;
            }
        }
        return $out;
    }

    /**
     * Attach plan for unassigned records (executed in ID chunks by BranchesReadinessJob).
     *
     * Order matters: shifts first (operators with exactly one assigned branch go there, others to $target),
     * then visits/procedures/orders inherit from the linked visit or the operator's shift of that day,
     * and only the remainder falls to $target. With $simulate the predicates assume in-scope tables are
     * already assigned by earlier steps, so preview counts match the real run (legacy MyISAM: no rollback).
     *
     * @param list<string> $scopes
     * @return list<array{scope:string,label:string,table:string,set:string,set_params:list<int>,cond:string,cond_params:list<int>}>
     */
    public static function plan(int $target, array $scopes, bool $byStaff, bool $simulate): array
    {
        if ($target < 1 || BranchesRepository::find($target) === null) {
            throw new InvalidArgumentException(t('branches.err.not_found', ['id' => $target]));
        }
        $known = self::scopes();
        $want = [];
        foreach ($scopes as $s) {
            $s = (string)$s;
            if (isset($known[$s]) && BranchesSchema::hasBranchColumn($known[$s]['table'])) {
                $want[$s] = true;
            }
        }

        $steps = [];
        $add = static function (string $scope, string $label, string $set, array $setParams, string $cond, array $condParams = []) use (&$steps, $known): void {
            $steps[] = [
                'scope' => $scope,
                'label' => $label,
                'table' => $known[$scope]['table'],
                'set' => $set,
                'set_params' => array_values(array_map('intval', $setParams)),
                'cond' => $cond,
                'cond_params' => array_values(array_map('intval', $condParams)),
            ];
        };

        $hasShifts = BranchesSchema::hasBranchColumn('base_workweeks') && Database::tableExists('base_workweeks');
        $hasEvents = BranchesSchema::hasBranchColumn('base_events') && Database::tableExists('base_events');
        $shiftAssigned = ($simulate && isset($want['workweeks'])) ? '' : ' AND w.ID_BRANCH > 0';
        $eventAssigned = ($simulate && isset($want['events'])) ? '' : ' AND ev.ID_BRANCH > 0';

        // Index (ID_OPERATOR, DT): keep the shift-day window as a range on w.DT.
        $shiftWhere = static fn (string $opCol, string $dtCol): string =>
            "w.ID_OPERATOR = t.$opCol AND w.DT <= t.$dtCol AND w.DT > t.$dtCol - 86400";
        $shiftSet = static fn (string $opCol, string $dtCol): string =>
            '(SELECT w.ID_BRANCH FROM base_workweeks w WHERE ' . $shiftWhere($opCol, $dtCol)
            . ' AND w.ID_BRANCH > 0 ORDER BY w.DT DESC LIMIT 1)';
        $shiftCond = static fn (string $opCol, string $dtCol): string =>
            'EXISTS (SELECT 1 FROM base_workweeks w WHERE ' . $shiftWhere($opCol, $dtCol) . $shiftAssigned . ')';
        $eventSet = static fn (string $col): string =>
            "(SELECT ev.ID_BRANCH FROM base_events ev WHERE ev.ID = t.$col AND ev.ID_BRANCH > 0 LIMIT 1)";
        $eventCond = static fn (string $col): string =>
            "t.$col > 0 AND EXISTS (SELECT 1 FROM base_events ev WHERE ev.ID = t.$col$eventAssigned)";

        if (isset($want['workweeks'])) {
            if ($byStaff) {
                $byBranch = [];
                $opIds = Database::pdo()->query(
                    'SELECT DISTINCT ID_OPERATOR FROM base_workweeks WHERE ID_BRANCH = 0 AND ID_OPERATOR > 0'
                )->fetchAll(PDO::FETCH_COLUMN) ?: [];
                foreach ($opIds as $oid) {
                    $oid = (int)$oid;
                    if (BranchContext::hasNetworkAccess($oid)) {
                        continue;
                    }
                    $bids = StaffBranchesRepository::branchIdsForUser($oid);
                    if (count($bids) === 1) {
                        $byBranch[(int)$bids[0]][] = $oid;
                    }
                }
                foreach ($byBranch as $bid => $ops) {
                    $ph = implode(',', array_fill(0, count($ops), '?'));
                    $add('workweeks', 'branches.ready.step.by_staff', '?', [$bid], "t.ID_OPERATOR IN ($ph)", $ops);
                }
            }
            $add('workweeks', 'branches.ready.step.target', '?', [$target], '1 = 1');
        }

        if (isset($want['events'])) {
            if ($hasShifts) {
                $add('events', 'branches.ready.step.from_shift', $shiftSet('ID_OPERATOR', 'DTSTART'), [], $shiftCond('ID_OPERATOR', 'DTSTART'));
            }
            $add('events', 'branches.ready.step.target', '?', [$target], '1 = 1');
        }

        if (isset($want['procedures'])) {
            if ($hasEvents) {
                $add('procedures', 'branches.ready.step.from_event', $eventSet('ID_EVENT_PARENT'), [], $eventCond('ID_EVENT_PARENT'));
            }
            if ($hasShifts) {
                $add('procedures', 'branches.ready.step.from_shift', $shiftSet('ID_OPERATOR', 'DTSTART'), [], $shiftCond('ID_OPERATOR', 'DTSTART'));
            }
            $add('procedures', 'branches.ready.step.target', '?', [$target], '1 = 1');
        }

        if (isset($want['orders'])) {
            if ($hasEvents) {
                $add('orders', 'branches.ready.step.from_event', $eventSet('ID_EVENT_USE'), [], $eventCond('ID_EVENT_USE'));
            }
            if ($hasShifts) {
                $add('orders', 'branches.ready.step.from_shift', $shiftSet('ID_COSMETOLOG', 'DT_EVENT_NEW'), [], $shiftCond('ID_COSMETOLOG', 'DT_EVENT_NEW'));
            }
            $add('orders', 'branches.ready.step.target', '?', [$target], '1 = 1');
        }

        foreach (['tables', 'resources', 'cabinets', 'stocks', 'accounts', 'site_hosts', 'calls'] as $scope) {
            if (isset($want[$scope])) {
                $add($scope, 'branches.ready.step.target', '?', [$target], '1 = 1');
            }
        }

        return $steps;
    }

    /** @return array{0:int,1:int}|null min/max ID of still unassigned rows */
    public static function unassignedIdRange(string $table): ?array
    {
        $row = Database::pdo()->query('SELECT MIN(ID), MAX(ID) FROM `' . $table . '` WHERE ID_BRANCH = 0')->fetch(PDO::FETCH_NUM);
        if (!$row || $row[0] === null) {
            return null;
        }
        return [(int)$row[0], (int)$row[1]];
    }

    /**
     * Run one step over [fromId, toId]. Preview counts rows not covered by earlier steps of the same scope.
     *
     * @param array{scope:string,table:string,set:string,set_params:list<int>,cond:string,cond_params:list<int>} $step
     * @param list<array{cond:string,cond_params:list<int>}> $earlier
     */
    public static function runChunk(array $step, int $fromId, int $toId, bool $dryRun, array $earlier = []): int
    {
        $pdo = Database::pdo();
        $table = '`' . $step['table'] . '`';
        if ($dryRun) {
            $not = '';
            $notParams = [];
            foreach ($earlier as $prev) {
                $not .= ' AND NOT (' . $prev['cond'] . ')';
                array_push($notParams, ...$prev['cond_params']);
            }
            $st = $pdo->prepare(
                "SELECT COUNT(*) FROM $table t WHERE t.ID_BRANCH = 0 AND t.ID BETWEEN ? AND ? AND ({$step['cond']})$not"
            );
            $st->execute(array_merge([$fromId, $toId], $step['cond_params'], $notParams));
            return (int)$st->fetchColumn();
        }
        $st = $pdo->prepare(
            "UPDATE $table t SET t.ID_BRANCH = {$step['set']} WHERE t.ID_BRANCH = 0 AND t.ID BETWEEN ? AND ? AND ({$step['cond']})"
        );
        $st->execute(array_merge($step['set_params'], [$fromId, $toId], $step['cond_params']));
        return $st->rowCount();
    }
}
