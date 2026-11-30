<?php
declare(strict_types=1);

/**
 * Surface A (/agent/budget/*) — agent_token JSON twin of the budget pages.
 *
 * Handlers return `['ok' => bool, …, 'http' => int]`. Every GET payload is passed through
 * EventBus `budget.agent.payload` so other modules can attach extra keys (`data{}`) without a fork.
 */
final class BudgetAgentOps
{
    public static function register(): void
    {
        AgentOps::registerModuleOp('GET', '/agent/budget/status', 'budget.agent.status', [self::class, 'status'], [
            'description' => 'Budget diagnose: tables, articles, planned months, current-month break-even snapshot, settings, issues[]',
        ]);
        AgentOps::registerModuleOp('GET', '/agent/budget/articles', 'budget.agent.articles', [self::class, 'articlesList'], [
            'description' => 'List budget articles (bound to DPS move types) + allowed kinds/sections/scopes/behaviors',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/budget/articles', 'budget.agent.articles.save', [self::class, 'articlesSave'], [
            'description' => 'Create/update an article; body: id?, code, name, kind, section, type_id, behavior, flag_mkt, scope, sort, enabled',
            'body' => ['id', 'code', 'name', 'kind', 'section', 'type_id', 'behavior', 'flag_mkt', 'scope', 'sort', 'enabled'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/budget/articles/delete', 'budget.agent.articles.delete', [self::class, 'articlesDelete'], [
            'description' => 'Delete an article with its plan lines; body: id. Refused (409, alternative=disable) when the article has lines in locked past months — disable it instead (POST /agent/budget/articles with enabled=0). Needs app.agent_allow_delete=1. Response carries usage{lines,months,locked_lines,…}',
            'body' => ['id'],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/budget/be', 'budget.agent.be', [self::class, 'be'], [
            'description' => 'Break-even JSON: snapshot of the month plan, plan, month_sheet, week_sheet (?ym=&branch_id=)',
            'query' => ['ym', 'branch_id'],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/budget/plan', 'budget.agent.plan', [self::class, 'planGet'], [
            'description' => 'Month plan (lines per article: mode pct|amount) + guard (past/current/future) + revisions (?ym=YYYY-MM&branch_id=)',
            'query' => ['ym', 'branch_id'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/budget/plan', 'budget.agent.plan.save', [self::class, 'planSave'], [
            'description' => 'Save the month plan; past months are locked, the current month needs confirm=1 once money has moved; body: ym, branch_id?, lines{article_id:{mode,pct,amount}} or pct{article_id:percent}, variant?, target_revenue?, note?, confirm?; copy_from=YYYY-MM copies another month',
            'body' => ['ym', 'branch_id', 'lines', 'pct', 'variant', 'target_revenue', 'note', 'copy_from', 'confirm'],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/budget/history', 'budget.agent.history', [self::class, 'history'], [
            'description' => 'Accepted plans of the year: per month plan vs fact, revisions, lock state; per article plan/fact (?year=YYYY&branch_id=)',
            'query' => ['year', 'branch_id'],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/budget/analytics', 'budget.agent.analytics', [self::class, 'analytics'], [
            'description' => 'Average monthly spend distribution per article and the three scenario variants (?window=r12|year|all&branch_id=)',
            'query' => ['window', 'branch_id'],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/budget/settings', 'budget.agent.settings', [self::class, 'settingsGet'], [
            'description' => 'Budget settings (resolved values + defaults)',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/budget/settings', 'budget.agent.settings.save', [self::class, 'settingsSave'], [
            'description' => 'Save settings; body: variant_shift_pct, analytics_window, tolerance_warn_pct, tolerance_crit_pct, tolerance_abs_floor, plan_input, week_split, month_basis, type_rollup, cost_plan_base, revenue_source, unallocated_row, be_exclude_kinds, be_target_profit, income_metrics_off (list / comma-separated metric or family ids that are not planned), income_staff_detail (by_service|total), income_goods_detail (on|off)',
            'body' => [
                'variant_shift_pct', 'analytics_window', 'tolerance_warn_pct', 'tolerance_crit_pct', 'tolerance_abs_floor',
                'plan_input', 'week_split', 'month_basis', 'type_rollup', 'cost_plan_base', 'revenue_source', 'unallocated_row', 'be_exclude_kinds', 'be_target_profit',
                'income_metrics_off', 'income_staff_detail', 'income_goods_detail',
            ],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/budget/income', 'budget.agent.income', [self::class, 'incomeGet'], [
            'description' => 'Income plan of a month and branch level: plan lines, facts per metric, metric registry, check against the budget target (?ym=YYYY-MM&branch_id=); mode=weeks[&week=Y-m-d] returns the week matrix instead',
            'query' => ['ym', 'branch_id', 'mode', 'week'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/budget/income', 'budget.agent.income.save', [self::class, 'incomeSave'], [
            'description' => 'Write the income plan of one level (branch_id 0 or a branch; "all" is read-only); body: ym, branch_id and one of: lines{metric_id:{plan_amount,plan_count}} [+ note] (merged over the saved month; merge=0 replaces it) | metric_id + plan_amount [+ plan_count] [mode=weeks&week=Y-m-d] (one cell) | autofill=1 [base=prev_month|prev_year, uplift_pct, empty_only] | purge=1',
            'body' => ['ym', 'branch_id', 'lines', 'note', 'merge', 'metric_id', 'plan_amount', 'plan_count', 'mode', 'week', 'autofill', 'base', 'uplift_pct', 'empty_only', 'purge'],
        ]);

        $routes = [
            '/agent/budget/status' => ['GET'],
            '/agent/budget/articles' => ['GET', 'POST'],
            '/agent/budget/articles/delete' => ['POST'],
            '/agent/budget/be' => ['GET'],
            '/agent/budget/plan' => ['GET', 'POST'],
            '/agent/budget/history' => ['GET'],
            '/agent/budget/analytics' => ['GET'],
            '/agent/budget/settings' => ['GET', 'POST'],
            '/agent/budget/income' => ['GET', 'POST'],
        ];
        foreach ($routes as $path => $methods) {
            ModuleManager::registerRoute($path, [
                'module' => 'budget',
                'public' => true,
                'csrf' => false,
                'methods' => $methods,
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function status(): array
    {
        $in = AgentOps::requestInput();
        $issues = [];
        $tables = BudgetArticlesRepository::tableReady();
        $plansReady = BudgetPlan::ready();
        if (!$tables) {
            $issues[] = ['code' => 'budget_no_tables', 'message' => 'Run migrate for budget'];
        }
        if (!ModuleManager::isEnabled('ledger')) {
            $issues[] = ['code' => 'budget_no_ledger', 'message' => 'Module ledger is disabled — facts come from DPS (base_account_moves)'];
        }
        $articles = $tables ? BudgetArticlesRepository::listAll(false) : [];
        $unbound = 0;
        $enabled = 0;
        foreach ($articles as $a) {
            if ((int)$a['enabled'] < 1) {
                continue;
            }
            $enabled++;
            if ((int)$a['type_id'] < 1 && (string)$a['kind'] !== 'rev') {
                $unbound++;
            }
        }
        if ($tables && $enabled === 0) {
            $issues[] = ['code' => 'budget_no_articles', 'message' => 'No enabled articles — POST /agent/budget/articles (bind each to a DPS move type)'];
        }
        if ($unbound > 0) {
            $issues[] = [
                'code' => 'budget_unbound_articles',
                'message' => $unbound . ' enabled article(s) without DPS type_id — POST /agent/budget/articles with type_id',
            ];
        }
        // Operating expenses of the last 12 months that no enabled article covers (sheet row «unallocated»).
        $unallocated = ['types_n' => 0, 'sum' => 0.0, 'from' => '', 'to' => '', 'types' => []];
        if ($tables && BudgetFact::ready()) {
            $uFrom = (int)strtotime('first day of -11 months midnight');
            $uTo = time() + 1;
            $byType = BudgetFact::unallocatedByType($uFrom, $uTo, BudgetBranch::ALL);
            arsort($byType);
            $names = class_exists('AccountMoveTypesRepository', false) ? AccountMoveTypesRepository::names(true) : [];
            $top = [];
            foreach (array_slice($byType, 0, 10, true) as $tid => $sum) {
                $top[] = ['type_id' => (int)$tid, 'name' => (string)($names[$tid] ?? ('#' . $tid)), 'sum' => $sum];
            }
            $unallocated = [
                'types_n' => count($byType),
                'sum' => round((float)array_sum($byType), 2),
                'from' => date('Y-m-d', $uFrom),
                'to' => date('Y-m-d', $uTo - 1),
                'types' => $top,
            ];
            if ($byType !== []) {
                $issues[] = [
                    'code' => 'budget_unallocated_spend',
                    'message' => $unallocated['types_n'] . ' operating expense type(s) have no enabled article but spent '
                        . number_format((float)$unallocated['sum'], 2, '.', '') . ' in the last 12 months — bind them to articles (POST /agent/budget/articles with type_id)',
                    'types_n' => $unallocated['types_n'],
                    'sum' => $unallocated['sum'],
                ];
            }
        }
        $planned = [];
        if (!$plansReady) {
            $issues[] = ['code' => 'budget_no_plan_tables', 'message' => 'Plan tables missing or outdated — run migrate for budget'];
        } else {
            $planned = BudgetPlan::plannedMonths(BudgetBranch::ALL);
            if ($planned === []) {
                $issues[] = ['code' => 'budget_no_plan', 'message' => 'No month plan yet — /budget/plan/edit or POST /agent/budget/plan'];
            }
        }
        $ym = date('Y-m');
        $be = [];
        if ($tables && $plansReady) {
            try {
                $be = BudgetBreakEven::snapshot($ym, 0);
            } catch (Throwable $e) {
                $be = ['ok' => false, 'error' => $e->getMessage()];
                $issues[] = ['code' => 'budget_be_failed', 'message' => $e->getMessage()];
            }
        }
        $out = [
            'ok' => $issues === [],
            'module' => 'budget',
            'enabled' => ModuleManager::isEnabled('budget'),
            'tables_ready' => $tables && $plansReady,
            'articles_n' => count($articles),
            'unbound_articles' => $unbound,
            'unallocated' => $unallocated,
            'planned_months' => $planned,
            'period_ym' => $ym,
            'be' => $be,
            'settings' => BudgetSettings::values(),
            'branches' => ['active' => BudgetBranch::isActive()],
            'issues' => $issues,
            'http' => 200,
        ];

        return self::withPayload('status', $in, $out);
    }

    /** @return array<string,mixed> */
    public static function articlesList(): array
    {
        $in = AgentOps::requestInput();
        $out = [
            'ok' => true,
            'items' => BudgetArticlesRepository::tableReady() ? BudgetArticlesRepository::listAll(false) : [],
            'kinds' => BudgetArticlesRepository::kinds(),
            'sections' => BudgetArticlesRepository::sections(),
            'scopes' => BudgetArticlesRepository::scopes(),
            'behaviors' => BudgetArticlesRepository::behaviors(),
            'http' => 200,
        ];

        return self::withPayload('articles', $in, $out);
    }

    /** @return array<string,mixed> */
    public static function articlesSave(): array
    {
        $in = AgentOps::requestInput();
        $id = isset($in['id']) ? (int)$in['id'] : 0;
        try {
            $newId = BudgetArticlesRepository::save($id > 0 ? $id : null, $in, ['context' => 'agent']);

            return [
                'ok' => true,
                'id' => $newId,
                'item' => BudgetArticlesRepository::find($newId),
                'http' => 200,
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
    }

    /** @return array<string,mixed> */
    public static function articlesDelete(): array
    {
        if (!AgentHttp::allowsDelete()) {
            return ['ok' => false, 'error' => t('core.entity.agent_delete_denied'), 'http' => 403];
        }
        $in = AgentOps::requestInput();

        return BudgetArticlesRepository::tryDelete((int)($in['id'] ?? 0), ['context' => 'agent']);
    }

    /** @return array<string,mixed> */
    public static function be(): array
    {
        $in = AgentOps::requestInput();
        $ym = isset($in['ym']) && preg_match('/^\d{4}-\d{2}$/', (string)$in['ym']) ? (string)$in['ym'] : date('Y-m');
        $branch = self::branch($in, 0);
        $be = BudgetBreakEven::snapshot($ym, $branch);
        $out = [
            'ok' => !empty($be['ok']),
            'notices' => BudgetBranch::notices($branch),
            'be' => $be,
            'target_revenue' => (float)($be['target_revenue'] ?? 0),
            'tbu' => [
                'be_revenue' => (float)($be['be_revenue'] ?? 0),
                'target_revenue' => (float)($be['target_revenue'] ?? 0),
                'fixed_opex' => (float)($be['fixed_opex'] ?? 0),
                'var_pct' => (float)($be['var_pct'] ?? 0),
                'target_profit' => (float)($be['target_profit'] ?? 0),
                'be_revenue_with_profit' => (float)($be['be_revenue_with_profit'] ?? 0),
            ],
            'month_plan' => BudgetPlan::find($ym, $branch),
            'period_ym' => $ym,
            'branch_id' => $branch,
            'month_sheet' => BudgetSheet::monthSheet($ym, $branch),
            'week_sheet' => BudgetSheet::weekSheet($ym, $branch),
            'drilldown' => [
                'moves_list' => '/ledger/moves',
                'query' => ['type_ids', 'direction', 'date_from', 'date_to'],
                'note' => 'Article rows include moves_href + type_id for ledger.moves.list',
            ],
            'http' => 200,
        ];

        return self::withPayload('be', array_merge($in, ['ym' => $ym, 'branch_id' => $branch]), $out);
    }

    /** @return array<string,mixed> */
    public static function planGet(): array
    {
        if (!BudgetPlan::ready()) {
            return ['ok' => false, 'error' => 'budget plan tables missing — migrate', 'http' => 503];
        }
        $in = AgentOps::requestInput();
        $ym = self::ym($in);
        $branch = self::branch($in, 0);
        $out = [
            'ok' => true,
            'period_ym' => $ym,
            'branch_id' => $branch,
            'notices' => BudgetBranch::notices($branch),
            'plan' => BudgetPlan::find($ym, $branch),
            'planned_months' => BudgetPlan::plannedMonths($branch),
            'state' => BudgetPlan::state($ym, null, $branch),
            'guard' => $branch >= 0 ? BudgetPlan::guard($ym, null, $branch) : null,
            'revisions' => $branch >= 0 ? BudgetPlan::revisions($ym, $branch) : [],
            'http' => 200,
        ];

        return self::withPayload('plan', array_merge($in, ['ym' => $ym, 'branch_id' => $branch]), $out);
    }

    /** @return array<string,mixed> */
    public static function planSave(): array
    {
        if (!BudgetPlan::ready()) {
            return ['ok' => false, 'error' => 'budget plan tables missing — migrate', 'http' => 503];
        }
        $in = AgentOps::requestInput();
        $ym = self::ym($in);
        $branch = self::branch($in, 0);
        if ($branch < 0) {
            return ['ok' => false, 'error' => 'branch_id must be 0 (network) or a branch id; "all" is read-only', 'http' => 400];
        }
        try {
            $from = trim((string)($in['copy_from'] ?? ''));
            if ($from !== '') {
                $res = BudgetPlan::copyTo($from, $ym, ['confirm' => !empty($in['confirm']), 'branch_id' => $branch, 'context' => 'agent'], $branch);
                if ($res === null) {
                    return ['ok' => false, 'error' => 'no plan for ' . $from, 'http' => 404];
                }
            } else {
                $lines = self::lines($in);
                $res = BudgetPlan::save($ym, $lines, [
                    'branch_id' => $branch,
                    'variant' => (string)($in['variant'] ?? ''),
                    'target_revenue' => (float)str_replace(',', '.', (string)($in['target_revenue'] ?? 0)),
                    'note' => (string)($in['note'] ?? ''),
                    'confirm' => !empty($in['confirm']) && (string)$in['confirm'] !== '0',
                    'context' => 'agent',
                ]);
            }
            $extra = is_array($res['data'] ?? null) ? $res['data'] : [];

            return ['ok' => true, 'period_ym' => $ym, 'branch_id' => $branch, 'http' => 200] + $res + $extra;
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
    }

    /** @return array<string,mixed> */
    public static function history(): array
    {
        $in = AgentOps::requestInput();
        $year = (int)($in['year'] ?? date('Y'));
        if ($year < 2000 || $year > 2100) {
            $year = (int)date('Y');
        }
        $branch = self::branch($in, 0);
        $out = ['ok' => true, 'year' => $year, 'branch_id' => $branch, 'notices' => BudgetBranch::notices($branch), 'http' => 200]
            + BudgetHistory::year($year, $branch);

        return self::withPayload('history', array_merge($in, ['year' => $year, 'branch_id' => $branch]), $out);
    }

    /** @return array<string,mixed> */
    public static function analytics(): array
    {
        $in = AgentOps::requestInput();
        $w = (string)($in['window'] ?? '');
        $w = in_array($w, BudgetAnalytics::WINDOWS, true) ? $w : BudgetSettings::analyticsWindow();
        $branch = self::branch($in, BudgetBranch::ALL);
        $an = BudgetAnalytics::compute($w, null, $branch);
        $out = [
            'ok' => true,
            'window' => $w,
            'branch_id' => $branch,
            'analysis' => $an,
            'variants' => BudgetScenarios::variants($an),
            'shift_pct' => BudgetSettings::variantShiftPct(),
            'http' => 200,
        ];

        return self::withPayload('analytics', array_merge($in, ['window' => $w, 'branch_id' => $branch]), $out);
    }

    /** @return array<string,mixed> */
    public static function settingsGet(): array
    {
        $in = AgentOps::requestInput();
        $out = [
            'ok' => true,
            'settings' => BudgetSettings::values(),
            'defaults' => BudgetSettings::defaults(),
            // every registered income metric / line family with `enabled` + `off_reason` (off|mode|requires)
            'income_metrics' => BudgetIncomeMetrics::describe(true),
            'http' => 200,
        ];

        return self::withPayload('settings', $in, $out);
    }

    /** @return array<string,mixed> */
    public static function settingsSave(): array
    {
        $in = AgentOps::requestInput();
        try {
            BudgetSettings::save($in);
            $ev = EventBus::emit('budget.settings.save', ['post' => $in, 'context' => 'agent', 'error' => '']);
            $err = trim((string)($ev['error'] ?? ''));
            if ($err !== '') {
                return ['ok' => false, 'error' => $err, 'http' => 400];
            }

            return self::settingsGet();
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }
    }

    /** @return array<string,mixed> */
    public static function incomeGet(): array
    {
        $in = AgentOps::requestInput();
        $ym = (string)($in['ym'] ?? '');
        $branch = self::branch($in, 0);
        $weeks = (string)($in['mode'] ?? '') === 'weeks';
        $out = $weeks
            ? BudgetIncomeAgent::weeks($ym, $branch, isset($in['week']) ? (string)$in['week'] : null)
            : BudgetIncomeAgent::get($ym, $branch);
        if (empty($out['ok'])) {
            return $out;
        }
        $out['mode'] = $weeks ? 'weeks' : 'month';
        $out['notices'] = BudgetBranch::notices($branch);

        return self::withPayload('income', array_merge($in, ['ym' => (string)$out['period_ym'], 'branch_id' => $branch]), $out);
    }

    /** @return array<string,mixed> */
    public static function incomeSave(): array
    {
        $in = AgentOps::requestInput();
        $branch = self::branch($in, 0);
        if (!array_key_exists('merge', $in)) {
            $in['merge'] = 1;
        }

        return BudgetIncomeAgent::save((string)($in['ym'] ?? ''), $branch, $in);
    }

    /** Valid `YYYY-MM` from input, else the next calendar month. */
    private static function ym(array $src): string
    {
        $ym = (string)($src['ym'] ?? '');
        if (preg_match('/^\d{4}-\d{2}$/', $ym)) {
            return $ym;
        }

        return date('Y-m', (int)strtotime('first day of next month'));
    }

    /** Branch from `branch_id` / `branch` (`all` = -1); $default when absent or invalid. */
    private static function branch(array $src, int $default): int
    {
        $v = $src['branch_id'] ?? $src['branch'] ?? null;
        if ($v === null || $v === '') {
            return $default;
        }
        if (is_string($v) && strtolower(trim($v)) === 'all') {
            return BudgetBranch::ALL;
        }
        if (!is_numeric($v)) {
            return $default;
        }
        $b = (int)$v;

        return $b < -1 ? $default : $b;
    }

    /**
     * Plan lines from body: `lines{article_id:{mode,pct,amount}|number}`, else legacy `pct{article_id:percent}`.
     *
     * @return array<int,mixed>
     */
    private static function lines(array $in): array
    {
        $src = is_array($in['lines'] ?? null) ? $in['lines'] : (is_array($in['pct'] ?? null) ? $in['pct'] : []);
        $out = [];
        foreach ($src as $aid => $raw) {
            if (!is_numeric($aid) || (int)$aid < 1) {
                continue;
            }
            $out[(int)$aid] = $raw;
        }

        return $out;
    }

    /**
     * Let other modules attach keys (`data{}`) to a GET payload; core keys always win.
     *
     * @param array<string,mixed> $params
     * @param array<string,mixed> $out
     * @return array<string,mixed>
     */
    private static function withPayload(string $op, array $params, array $out): array
    {
        $ev = EventBus::emit('budget.agent.payload', ['op' => $op, 'params' => $params, 'data' => []]);
        $data = is_array($ev['data'] ?? null) ? $ev['data'] : [];

        return $out + $data;
    }
}
