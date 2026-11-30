<?php
declare(strict_types=1);

/**
 * Month plan per branch level (base_budget_plans + _lines): target revenue and one line per article, entered
 * either as a percent of the target (`pct`) or as a sum (`amount`). AMOUNT always holds the resolved sum.
 * A past month is history (locked); the current month needs a confirmation once money moved in it;
 * every replaced version is kept in base_budget_plan_revisions.
 */
final class BudgetPlan
{
    public const STATE_PAST = 'past';
    public const STATE_CURRENT = 'current';
    public const STATE_FUTURE = 'future';

    public const MODES = ['pct', 'amount'];

    private const CONTEXTS = ['ui', 'agent', 'seed', 'migrate'];

    public static function ready(): bool
    {
        return Database::tableExists('base_budget_plans')
            && Database::tableExists('base_budget_plan_lines')
            && Database::columnExists('base_budget_plans', 'ID_BRANCH');
    }

    /**
     * Plan of one branch level, or (branch -1) all levels merged: targets and line amounts summed,
     * line pct recomputed from the merged target.
     *
     * @return array{id:int,period_ym:string,branch_id:int,variant:string,target_revenue:float,note:string,dt_update:int,
     *   lines:array<int,array{article_id:int,mode:string,pct:float,amount:float}>,branches?:list<int>}|null
     */
    public static function find(string $periodYm, int $branchId = 0): ?array
    {
        if (!self::ready() || !preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return null;
        }
        if ($branchId < 0) {
            return self::merged($periodYm);
        }
        foreach (self::loadMonth($periodYm, $branchId) as $plan) {
            return $plan;
        }
        return null;
    }

    /** True when the month has at least one line with a positive percent or sum. */
    public static function hasPlan(string $periodYm, int $branchId = 0): bool
    {
        $p = self::find($periodYm, $branchId);
        if ($p === null) {
            return false;
        }
        foreach ($p['lines'] as $ln) {
            if ($ln['pct'] > 0 || $ln['amount'] > 0) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> months (YYYY-MM) that have a plan, oldest first; branch -1 = on any level */
    public static function plannedMonths(int $branchId = 0): array
    {
        if (!self::ready()) {
            return [];
        }
        $sql = 'SELECT DISTINCT p.PERIOD_YM FROM base_budget_plans p
                WHERE EXISTS (SELECT 1 FROM base_budget_plan_lines l WHERE l.ID_PLAN = p.ID AND (l.PCT > 0 OR l.AMOUNT > 0))';
        $params = [];
        if ($branchId >= 0) {
            $sql .= ' AND p.ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $st = Database::pdo()->prepare($sql . ' ORDER BY p.PERIOD_YM ASC');
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $ym) {
            $out[] = (string)$ym;
        }
        return $out;
    }

    /** Next calendar month, the default address of a new plan. */
    public static function nextMonth(?int $now = null): string
    {
        $now = $now ?? time();
        return date('Y-m', (int)strtotime('+1 month', (int)mktime(0, 0, 0, (int)date('n', $now), 1, (int)date('Y', $now))));
    }

    /**
     * Where the plan month is on the calendar of its span (BudgetPeriods::monthSpan, setting `month_basis`):
     * a past plan is part of the history and cannot be edited, the current one can (see flows()), a future one is free.
     */
    public static function state(string $periodYm, ?int $now = null, int $branchId = 0): string
    {
        $now = $now ?? time();
        $span = BudgetPeriods::monthSpan($periodYm, BudgetPeriods::basis(null, ['ym' => $periodYm, 'branch_id' => $branchId]));
        if ($span === null) {
            $cur = date('Y-m', $now);
            return $periodYm < $cur ? self::STATE_PAST : ($periodYm === $cur ? self::STATE_CURRENT : self::STATE_FUTURE);
        }
        if ($now >= $span['end']) {
            return self::STATE_PAST;
        }
        return $now >= $span['from'] ? self::STATE_CURRENT : self::STATE_FUTURE;
    }

    /**
     * Money that already moved in the plan month on the accounts of the branch level. Subscribers of
     * `budget.plan.flows` may add their own items or override `has`.
     *
     * @return array{has:bool,dps_n:int,dps_sum:float,items:list<mixed>}
     */
    public static function flows(string $periodYm, int $branchId = 0): array
    {
        $flows = ['has' => false, 'dps_n' => 0, 'dps_sum' => 0.0, 'items' => []];
        $span = BudgetPeriods::monthSpan($periodYm, BudgetPeriods::basis(null, ['ym' => $periodYm, 'branch_id' => $branchId]));
        if ($span !== null && Database::tableExists('base_account_moves')) {
            $where = 'DELETED = 0 AND DT >= ? AND DT < ?';
            $params = [$span['from'], $span['end']];
            $accounts = BudgetBranch::accountIds($branchId);
            if ($accounts === null || $accounts !== []) {
                if ($accounts !== null) {
                    $where .= ' AND ID_ACCOUNT IN (' . implode(',', array_fill(0, count($accounts), '?')) . ')';
                    $params = array_merge($params, $accounts);
                }
                $st = Database::pdo()->prepare("SELECT COUNT(*), COALESCE(SUM(SUMM), 0) FROM base_account_moves WHERE $where");
                $st->execute($params);
                $r = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
                $flows['dps_n'] = (int)$r[0];
                $flows['dps_sum'] = round((float)$r[1], 2);
                $flows['has'] = $flows['dps_n'] > 0;
            }
        }
        $payload = EventBus::emit('budget.plan.flows', [
            'ym' => $periodYm,
            'branch_id' => $branchId,
            'span' => $span !== null ? ['from' => $span['from'], 'to' => $span['to'], 'end' => $span['end'], 'basis' => $span['basis']] : null,
            'flows' => $flows,
        ]);
        if (is_array($payload) && is_array($payload['flows'] ?? null)) {
            $flows = $payload['flows'] + $flows;
        }
        $flows['has'] = !empty($flows['has']);
        $flows['items'] = array_values((array)($flows['items'] ?? []));
        return $flows;
    }

    /**
     * What editing this month's plan of the branch means right now.
     *
     * @return array{state:string,locked:bool,needs_confirm:bool,flows:array<string,mixed>}
     */
    public static function guard(string $periodYm, ?int $now = null, int $branchId = 0): array
    {
        $state = self::state($periodYm, $now, $branchId);
        $flows = $state === self::STATE_FUTURE
            ? ['has' => false, 'dps_n' => 0, 'dps_sum' => 0.0, 'items' => []]
            : self::flows($periodYm, $branchId);
        return [
            'state' => $state,
            'locked' => $state === self::STATE_PAST,
            'needs_confirm' => $state === self::STATE_CURRENT && !empty($flows['has']),
            'flows' => $flows,
        ];
    }

    /**
     * Versions of the month plan that were replaced by an edit, newest first (branch -1 = every level).
     *
     * @return list<array{id:int,branch_id:int,dt:int,user_id:int,user:string,target_revenue:float,pct:array<int,float>,
     *   lines:array<int,array{mode:string,pct:float,amount:float}>,had_flows:bool,note:string}>
     */
    public static function revisions(string $periodYm, int $branchId = 0): array
    {
        if (!Database::tableExists('base_budget_plan_revisions')) {
            return [];
        }
        $sql = 'SELECT ID, ID_BRANCH, DT, ID_USER, TARGET_REVENUE, LINES_JSON, HAD_FLOWS, NOTE FROM base_budget_plan_revisions
                WHERE PERIOD_YM = ?';
        $params = [$periodYm];
        if ($branchId >= 0) {
            $sql .= ' AND ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $st = Database::pdo()->prepare($sql . ' ORDER BY ID DESC');
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $target = (float)$r['TARGET_REVENUE'];
            $lines = [];
            $pct = [];
            $decoded = json_decode((string)($r['LINES_JSON'] ?? ''), true);
            foreach (is_array($decoded) ? $decoded : [] as $aid => $v) {
                if (is_array($v)) {
                    $mode = (string)($v['mode'] ?? 'pct') === 'amount' ? 'amount' : 'pct';
                    $p = (float)($v['pct'] ?? 0);
                    $amount = (float)($v['amount'] ?? ($target > 0 ? round($target * $p / 100.0, 2) : 0.0));
                } else {
                    $mode = 'pct';
                    $p = (float)$v;
                    $amount = $target > 0 ? round($target * $p / 100.0, 2) : 0.0;
                }
                $lines[(int)$aid] = ['mode' => $mode, 'pct' => $p, 'amount' => $amount];
                $pct[(int)$aid] = $p;
            }
            $uid = (int)$r['ID_USER'];
            $out[] = [
                'id' => (int)$r['ID'],
                'branch_id' => (int)$r['ID_BRANCH'],
                'dt' => (int)$r['DT'],
                'user_id' => $uid,
                'user' => $uid > 0 && class_exists('UsersRepository') ? UsersRepository::nameById($uid) : '',
                'target_revenue' => $target,
                'pct' => $pct,
                'lines' => $lines,
                'had_flows' => (int)$r['HAD_FLOWS'] > 0,
                'note' => (string)$r['NOTE'],
            ];
        }
        return $out;
    }

    /** @return array<string,int> month => number of replaced versions (branch -1 = every level) */
    public static function revisionCounts(int $branchId = 0): array
    {
        if (!Database::tableExists('base_budget_plan_revisions')) {
            return [];
        }
        $sql = 'SELECT PERIOD_YM, COUNT(*) AS n FROM base_budget_plan_revisions';
        $params = [];
        if ($branchId >= 0) {
            $sql .= ' WHERE ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $st = Database::pdo()->prepare($sql . ' GROUP BY PERIOD_YM');
        $st->execute($params);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $out[(string)$r['PERIOD_YM']] = (int)$r['n'];
        }
        return $out;
    }

    /**
     * Save the month plan of a branch level.
     *
     * @param array<int|string,mixed> $lines article id => ['mode'=>pct|amount,'pct'=>…,'amount'=>…] or => percent
     * @param array{branch_id?:int,variant?:string,target_revenue?:float,note?:string,confirm?:bool,context?:string,force?:bool} $opts
     * @return array{plan:array<string,mixed>,data:array<string,mixed>,redirect:string,flash:string}
     */
    public static function save(string $periodYm, array $lines, array $opts = [], int $branchId = 0): array
    {
        if (!self::ready()) {
            throw new RuntimeException(t('budget.err.no_table'));
        }
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            throw new InvalidArgumentException(t('budget.plan.err.month'));
        }
        $branchId = $branchId !== 0 ? $branchId : (int)($opts['branch_id'] ?? 0);
        if ($branchId < 0) {
            throw new InvalidArgumentException(t('budget.plan.err.branch'));
        }
        $context = (string)($opts['context'] ?? 'ui');
        if (!in_array($context, self::CONTEXTS, true)) {
            $context = 'ui';
        }
        $force = !empty($opts['force']) && ($context === 'seed' || $context === 'migrate');
        if (!$force && !BudgetBranch::canWrite($branchId)) {
            throw new RuntimeException(t('budget.branch.err.forbidden'));
        }
        $hadFlows = false;
        if (!$force) {
            $g = self::guard($periodYm, null, $branchId);
            if ($g['locked']) {
                throw new RuntimeException(t('budget.plan.err.locked', ['ym' => $periodYm]));
            }
            $hadFlows = !empty($g['flows']['has']);
            if ($g['needs_confirm'] && empty($opts['confirm'])) {
                $n = (int)($g['flows']['dps_n'] ?? 0);
                $sum = number_format((float)($g['flows']['dps_sum'] ?? 0), 0, '.', ' ');
                throw new InvalidArgumentException(t('budget.plan.err.confirm', [
                    'n' => (string)$n,
                    'sum' => $sum,
                ]));
            }
        } else {
            $hadFlows = self::state($periodYm, null, $branchId) !== self::STATE_FUTURE && !empty(self::flows($periodYm, $branchId)['has']);
        }

        $articles = [];
        foreach (BudgetArticlesRepository::listAll(true) as $a) {
            if ((string)$a['kind'] === 'rev') {
                continue;
            }
            if ($branchId > 0 && (string)$a['scope'] === 'network') {
                continue;
            }
            $articles[(int)$a['id']] = $a;
        }
        $target = round(max(0.0, (float)($opts['target_revenue'] ?? 0)), 2);
        $planInput = (string)BudgetSettings::get('plan_input', ['ym' => $periodYm, 'branch_id' => $branchId, 'scope' => 'plan']);

        $clean = [];
        $sumPct = 0.0;
        foreach ($lines as $aid => $raw) {
            $aid = (int)$aid;
            if (!isset($articles[$aid])) {
                continue;
            }
            $name = (string)$articles[$aid]['name'];
            if (is_array($raw)) {
                $mode = (string)($raw['mode'] ?? 'pct') === 'amount' ? 'amount' : 'pct';
                $value = $mode === 'amount' ? ($raw['amount'] ?? 0) : ($raw['pct'] ?? 0);
            } else {
                $mode = 'pct';
                $value = $raw;
            }
            $num = self::num($value);
            if ($num === null) {
                throw new InvalidArgumentException(t($mode === 'amount' ? 'budget.plan.err.amount' : 'budget.plan.err.pct', ['name' => $name]));
            }
            if ($mode === 'amount') {
                $amount = round($num, 2);
                if ($amount < 0) {
                    throw new InvalidArgumentException(t('budget.plan.err.amount', ['name' => $name]));
                }
                if ($amount <= 0) {
                    continue;
                }
                if ($planInput === 'pct') {
                    throw new InvalidArgumentException(t('budget.plan.err.input_pct', ['name' => $name]));
                }
                $pct = $target > 0 ? round(100.0 * $amount / $target, 2) : 0.0;
            } else {
                $pct = round($num, 2);
                if ($pct < 0 || $pct > 100) {
                    throw new InvalidArgumentException(t('budget.plan.err.pct', ['name' => $name]));
                }
                if ($pct <= 0) {
                    continue;
                }
                if ($planInput === 'amount') {
                    throw new InvalidArgumentException(t('budget.plan.err.input_amount', ['name' => $name]));
                }
                $amount = $target > 0 ? round($target * $pct / 100.0, 2) : 0.0;
                $sumPct += $pct;
            }
            $clean[$aid] = ['article_id' => $aid, 'mode' => $mode, 'pct' => $pct, 'amount' => $amount];
        }
        if ($clean === []) {
            throw new InvalidArgumentException(t('budget.plan.err.empty'));
        }
        if ($sumPct > 100.0001) {
            throw new InvalidArgumentException(t('budget.plan.err.sum', ['sum' => number_format($sumPct, 2, '.', '')]));
        }
        ksort($clean);
        $variant = (string)($opts['variant'] ?? '');
        if (!in_array($variant, BudgetScenarios::VARIANTS, true)) {
            $variant = '';
        }
        $note = mb_substr(trim((string)($opts['note'] ?? '')), 0, 255);

        $check = EventBus::emit('budget.plan.saving', [
            'ym' => $periodYm,
            'branch_id' => $branchId,
            'lines' => array_values($clean),
            'target' => $target,
            'context' => $context,
            'force' => $force,
            'error' => '',
        ]);
        $error = is_array($check) ? trim((string)($check['error'] ?? '')) : '';
        if ($error !== '' && !$force) {
            throw new InvalidArgumentException($error);
        }

        $pdo = Database::pdo();
        $now = time();
        $old = self::find($periodYm, $branchId);
        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }
        try {
            if ($old !== null) {
                $oldLines = self::canonical($old['lines']);
                if ($oldLines !== [] && ($oldLines != self::canonical($clean) || abs((float)$old['target_revenue'] - $target) > 0.004)) {
                    $pdo->prepare(
                        'INSERT INTO base_budget_plan_revisions (PERIOD_YM, ID_BRANCH, DT, ID_USER, TARGET_REVENUE, LINES_JSON, HAD_FLOWS, NOTE)
                         VALUES (?,?,?,?,?,?,?,?)'
                    )->execute([
                        $periodYm, $branchId, $now, Auth::userId(), (float)$old['target_revenue'],
                        json_encode($oldLines, JSON_FORCE_OBJECT), $hadFlows ? 1 : 0, mb_substr((string)$old['note'], 0, 255),
                    ]);
                }
            }
            $planId = $old !== null ? (int)$old['id'] : 0;
            if ($planId > 0) {
                $pdo->prepare('UPDATE base_budget_plans SET VARIANT = ?, TARGET_REVENUE = ?, NOTE = ?, DT_UPDATE = ? WHERE ID = ?')
                    ->execute([$variant, $target, $note, $now, $planId]);
            } else {
                $pdo->prepare(
                    'INSERT INTO base_budget_plans (PERIOD_YM, ID_BRANCH, VARIANT, TARGET_REVENUE, NOTE, DT_UPDATE) VALUES (?,?,?,?,?,?)'
                )->execute([$periodYm, $branchId, $variant, $target, $note, $now]);
                $planId = (int)$pdo->lastInsertId();
            }
            $pdo->prepare('DELETE FROM base_budget_plan_lines WHERE ID_PLAN = ?')->execute([$planId]);
            $ins = $pdo->prepare('INSERT INTO base_budget_plan_lines (ID_PLAN, ID_ARTICLE, MODE, PCT, AMOUNT) VALUES (?,?,?,?,?)');
            foreach ($clean as $aid => $ln) {
                $ins->execute([$planId, $aid, $ln['mode'], $ln['pct'], $ln['amount']]);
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

        $plan = (array)self::find($periodYm, $branchId);
        $after = EventBus::emit('budget.plan.saved', [
            'ym' => $periodYm,
            'branch_id' => $branchId,
            'plan' => $plan,
            'previous' => $old,
            'user_id' => Auth::userId(),
            'context' => $context,
            'network' => self::networkSummary($periodYm),
            'data' => [],
            'redirect' => '',
            'flash' => '',
        ]);
        $after = is_array($after) ? $after : [];
        return [
            'plan' => $plan,
            'data' => is_array($after['data'] ?? null) ? $after['data'] : [],
            'redirect' => (string)($after['redirect'] ?? ''),
            'flash' => (string)($after['flash'] ?? ''),
        ];
    }

    /**
     * Copy one month's lines (with their modes) to another month of the same branch level.
     *
     * @param array<string,mixed> $opts passed to save() (confirm / force / context)
     * @return array{plan:array<string,mixed>,data:array<string,mixed>,redirect:string,flash:string}|null
     */
    public static function copyTo(string $fromYm, string $toYm, array $opts = [], int $branchId = 0): ?array
    {
        $branchId = $branchId !== 0 ? $branchId : (int)($opts['branch_id'] ?? 0);
        $src = self::find($fromYm, $branchId);
        if ($src === null) {
            return null;
        }
        $lines = [];
        foreach ($src['lines'] as $aid => $ln) {
            $lines[$aid] = ['mode' => $ln['mode'], 'pct' => $ln['pct'], 'amount' => $ln['amount']];
        }
        return self::save($toYm, $lines, ['branch_id' => $branchId] + $opts + [
            'variant' => $src['variant'],
            'target_revenue' => $src['target_revenue'],
            'note' => $src['note'],
        ]);
    }

    /**
     * Network total of a month over every level. Level-0 percent lines use as base the summed target of the
     * branch plans when there are any (network costs are a share of the branches' revenue), else their own target.
     *
     * @return array{target:float,amount_by_article:array<int,float>}
     */
    public static function networkSummary(string $periodYm): array
    {
        $out = ['target' => 0.0, 'amount_by_article' => []];
        if (!self::ready() || !preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            return $out;
        }
        $plans = self::loadMonth($periodYm, null);
        $branchTarget = 0.0;
        foreach ($plans as $p) {
            $out['target'] += $p['target_revenue'];
            if ($p['branch_id'] > 0) {
                $branchTarget += $p['target_revenue'];
            }
        }
        foreach ($plans as $p) {
            foreach ($p['lines'] as $aid => $ln) {
                $amount = $ln['amount'];
                if ($p['branch_id'] === 0 && $ln['mode'] === 'pct' && $branchTarget > 0) {
                    $amount = round($branchTarget * $ln['pct'] / 100.0, 2);
                }
                $out['amount_by_article'][$aid] = round(($out['amount_by_article'][$aid] ?? 0.0) + $amount, 2);
            }
        }
        $out['target'] = round($out['target'], 2);
        ksort($out['amount_by_article']);
        return $out;
    }

    /** @return array<string,mixed>|null */
    private static function merged(string $periodYm): ?array
    {
        $plans = self::loadMonth($periodYm, null);
        if ($plans === []) {
            return null;
        }
        if (count($plans) === 1) {
            $only = $plans[0];
            $only['branches'] = [$only['branch_id']];
            $only['branch_id'] = BudgetBranch::ALL;
            return $only;
        }
        $net = self::networkSummary($periodYm);
        $target = $net['target'];
        $modes = [];
        $variants = [];
        $branches = [];
        $dt = 0;
        foreach ($plans as $p) {
            $branches[] = $p['branch_id'];
            $variants[$p['variant']] = true;
            $dt = max($dt, $p['dt_update']);
            foreach ($p['lines'] as $aid => $ln) {
                $modes[$aid][$ln['mode']] = true;
            }
        }
        $lines = [];
        foreach ($net['amount_by_article'] as $aid => $amount) {
            $lines[$aid] = [
                'article_id' => $aid,
                'mode' => count($modes[$aid] ?? []) === 1 ? (string)array_key_first($modes[$aid]) : 'amount',
                'pct' => $target > 0 ? round(100.0 * $amount / $target, 2) : 0.0,
                'amount' => $amount,
            ];
        }
        return [
            'id' => 0,
            'period_ym' => $periodYm,
            'branch_id' => BudgetBranch::ALL,
            'variant' => count($variants) === 1 ? (string)array_key_first($variants) : '',
            'target_revenue' => $target,
            'note' => '',
            'dt_update' => $dt,
            'lines' => $lines,
            'branches' => $branches,
        ];
    }

    /**
     * Plans of a month (one branch level, or every level when $branchId is null), ordered by branch.
     *
     * @return list<array{id:int,period_ym:string,branch_id:int,variant:string,target_revenue:float,note:string,dt_update:int,
     *   lines:array<int,array{article_id:int,mode:string,pct:float,amount:float}>}>
     */
    private static function loadMonth(string $periodYm, ?int $branchId): array
    {
        $pdo = Database::pdo();
        $sql = 'SELECT ID, PERIOD_YM, ID_BRANCH, VARIANT, TARGET_REVENUE, NOTE, DT_UPDATE FROM base_budget_plans WHERE PERIOD_YM = ?';
        $params = [$periodYm];
        if ($branchId !== null) {
            $sql .= ' AND ID_BRANCH = ?';
            $params[] = $branchId;
        }
        $st = $pdo->prepare($sql . ' ORDER BY ID_BRANCH ASC');
        $st->execute($params);
        $plans = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $h) {
            $plans[(int)$h['ID']] = [
                'id' => (int)$h['ID'],
                'period_ym' => (string)$h['PERIOD_YM'],
                'branch_id' => (int)$h['ID_BRANCH'],
                'variant' => (string)$h['VARIANT'],
                'target_revenue' => (float)$h['TARGET_REVENUE'],
                'note' => (string)($h['NOTE'] ?? ''),
                'dt_update' => (int)$h['DT_UPDATE'],
                'lines' => [],
            ];
        }
        if ($plans === []) {
            return [];
        }
        $ids = array_keys($plans);
        $stl = $pdo->prepare(
            'SELECT ID_PLAN, ID_ARTICLE, MODE, PCT, AMOUNT FROM base_budget_plan_lines
             WHERE ID_PLAN IN (' . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY ID_ARTICLE ASC'
        );
        $stl->execute($ids);
        foreach ($stl->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $aid = (int)$r['ID_ARTICLE'];
            $plans[(int)$r['ID_PLAN']]['lines'][$aid] = [
                'article_id' => $aid,
                'mode' => (string)$r['MODE'] === 'amount' ? 'amount' : 'pct',
                'pct' => (float)$r['PCT'],
                'amount' => (float)$r['AMOUNT'],
            ];
        }
        return array_values($plans);
    }

    /**
     * Comparable form of lines: article id => {mode, pct, amount}, positive lines only.
     *
     * @param array<int,array<string,mixed>> $lines
     * @return array<int,array{mode:string,pct:float,amount:float}>
     */
    private static function canonical(array $lines): array
    {
        $out = [];
        foreach ($lines as $aid => $ln) {
            $pct = round((float)($ln['pct'] ?? 0), 2);
            $amount = round((float)($ln['amount'] ?? 0), 2);
            if ($pct <= 0 && $amount <= 0) {
                continue;
            }
            $out[(int)$aid] = [
                'mode' => (string)($ln['mode'] ?? 'pct') === 'amount' ? 'amount' : 'pct',
                'pct' => $pct,
                'amount' => $amount,
            ];
        }
        ksort($out);
        return $out;
    }

    /** @param mixed $raw */
    private static function num($raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float)$raw;
        }
        if ($raw === null) {
            return 0.0;
        }
        if (!is_string($raw)) {
            return null;
        }
        $s = str_replace([',', ' '], ['.', ''], trim($raw));
        if ($s === '') {
            return 0.0;
        }
        return is_numeric($s) ? (float)$s : null;
    }
}
