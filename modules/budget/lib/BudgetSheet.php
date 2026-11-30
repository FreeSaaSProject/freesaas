<?php
declare(strict_types=1);

/**
 * The plan/fact sheet: ONE builder for the year, month and week scales.
 *
 * The OSS meaning of a cell is: plan = percent × base (or a fixed amount) of the budget plan, fact = DPS of the
 * article's type (BudgetFact). Other modules may replace the cells (`budget.sheet.cells`), the section titles and
 * derived rows (`budget.sheet.layout`) and add blocks / extra rows / totals (`budget.sheet.blocks`).
 *
 * Period rows (what BudgetHistory builds and `matrix()` / `cells()` consume), one per column:
 *   key, ym, state (past|current|future), has_plan, target (revenue plan of the column), plan_base (revenue base the
 *   cost plans are measured on), income (fact revenue, 0 for a future column), cells[article_id] = cell.
 * Cell: plan, fact (null for a future column), plan_pct, fact_pct (null when there is no income), optional href.
 */
final class BudgetSheet
{
    /** Default section keys, in sheet order. */
    public const SECTION_KEYS = ['revenue', 'variable', 'fixed', 'below'];

    /** Layout section key of the row «expenses no article covers» (no articles, filled by BudgetFact::unallocated). */
    public const UNALLOCATED = 'unallocated';

    private const FUTURE = 'future';

    /** @var array{warn:float,crit:float,floor:float}|null */
    private static ?array $tol = null;

    // ------------------------------------------------------------------ layout / tolerance

    /**
     * Sheet layout: sections (by article `section`), derived rows, labels, tolerance and week split.
     * Subscribers of `budget.sheet.layout` may change any of the keys.
     *
     * @param list<array<string,mixed>> $articles
     * @return array{
     *   scope:string,
     *   sections:list<array{key:string,label:string,total_key:string,total_label:string,band:string}>,
     *   derived:list<array{key:string,label:string,after:string,subtract:list<string>}>,
     *   labels:array<string,string>,
     *   tolerance:array{warn:float,crit:float,floor:float},
     *   week_split:string
     * }
     */
    public static function layout(string $scope, array $articles): array
    {
        $ctx = ['scope' => $scope];
        $warn = self::numSetting('tolerance_warn_pct', $ctx, 5.0);
        $crit = self::numSetting('tolerance_crit_pct', $ctx, 10.0);
        $floor = self::numSetting('tolerance_abs_floor', $ctx, 1.0);
        $split = (string)BudgetSettings::get('week_split', $ctx);

        $payload = [
            'scope' => $scope,
            'articles' => $articles,
            'sections' => [
                [
                    'key' => 'revenue',
                    'label' => t('budget.sheet.section.revenue'),
                    'total_key' => 'revenue',
                    'total_label' => t('budget.sheet.revenue_total'),
                    'band' => 'income',
                ],
                [
                    'key' => 'variable',
                    'label' => t('budget.sheet.section.variable'),
                    'total_key' => 'variable_total',
                    'total_label' => t('budget.sheet.variable_total'),
                    'band' => 'cost',
                ],
                [
                    'key' => 'fixed',
                    'label' => t('budget.sheet.section.fixed'),
                    'total_key' => 'fixed_total',
                    'total_label' => t('budget.sheet.fixed_total'),
                    'band' => 'cost',
                ],
                [
                    // No articles: the operating expenses that no article covers (BudgetFact::unallocated);
                    // shown only when it has a fact (setting `unallocated_row`).
                    'key' => self::UNALLOCATED,
                    'label' => t('budget.sheet.unallocated'),
                    'total_key' => self::UNALLOCATED,
                    'total_label' => t('budget.sheet.unallocated'),
                    'band' => 'cost',
                ],
                [
                    'key' => 'below',
                    'label' => t('budget.sheet.section.below'),
                    'total_key' => 'below_total',
                    'total_label' => t('budget.sheet.below_total'),
                    'band' => 'cost',
                ],
            ],
            'derived' => [
                ['key' => 'margin', 'label' => t('budget.sheet.margin'), 'after' => 'variable', 'subtract' => ['variable']],
                ['key' => 'operating', 'label' => t('budget.sheet.operating'), 'after' => self::UNALLOCATED, 'subtract' => ['variable', 'fixed', self::UNALLOCATED]],
                ['key' => 'net', 'label' => t('budget.sheet.net'), 'after' => 'below', 'subtract' => ['variable', 'fixed', self::UNALLOCATED, 'below']],
            ],
            'labels' => ['revenue' => t('budget.sheet.revenue_total')],
            'tolerance' => ['warn' => $warn, 'crit' => $crit, 'floor' => $floor],
            'week_split' => $split,
        ];
        $out = EventBus::emit('budget.sheet.layout', $payload);
        if (!is_array($out)) {
            $out = $payload;
        }

        $sections = [];
        foreach (is_array($out['sections'] ?? null) ? $out['sections'] : [] as $s) {
            if (!is_array($s) || (string)($s['key'] ?? '') === '') {
                continue;
            }
            $key = (string)$s['key'];
            $label = (string)($s['label'] ?? $key);
            $sections[] = [
                'key' => $key,
                'label' => $label,
                'total_key' => (string)($s['total_key'] ?? ($key . '_total')),
                'total_label' => (string)($s['total_label'] ?? $label),
                'band' => (string)($s['band'] ?? ($key === 'revenue' ? 'income' : 'cost')),
            ];
        }
        if ($sections === []) {
            $sections = $payload['sections'];
        }
        $derived = [];
        foreach (is_array($out['derived'] ?? null) ? $out['derived'] : [] as $d) {
            if (!is_array($d) || (string)($d['key'] ?? '') === '') {
                continue;
            }
            $sub = [];
            foreach (is_array($d['subtract'] ?? null) ? $d['subtract'] : [] as $k) {
                $sub[] = (string)$k;
            }
            $derived[] = [
                'key' => (string)$d['key'],
                'label' => (string)($d['label'] ?? $d['key']),
                'after' => (string)($d['after'] ?? ''),
                'subtract' => $sub,
            ];
        }
        $tolIn = is_array($out['tolerance'] ?? null) ? $out['tolerance'] : [];
        $tol = [
            'warn' => max(0.0, (float)($tolIn['warn'] ?? $warn)),
            'crit' => max(0.0, (float)($tolIn['crit'] ?? $crit)),
            'floor' => max(0.0, (float)($tolIn['floor'] ?? $floor)),
        ];
        self::$tol = $tol;
        $split = (string)($out['week_split'] ?? $split);
        $labels = [];
        foreach (is_array($out['labels'] ?? null) ? $out['labels'] : [] as $k => $v) {
            $labels[(string)$k] = (string)$v;
        }
        return [
            'scope' => $scope,
            'sections' => $sections,
            'derived' => $derived,
            'labels' => $labels,
            'tolerance' => $tol,
            'week_split' => $split === 'equal' ? 'equal' : 'days',
        ];
    }

    /** @return array{warn:float,crit:float,floor:float} */
    public static function tolerance(): array
    {
        if (self::$tol === null) {
            self::layout('tolerance', []);
        }
        return self::$tol ?? ['warn' => 5.0, 'crit' => 10.0, 'floor' => 1.0];
    }

    /**
     * Envelope check: income (revenue / margin / net) — fact >= plan; cost — fact <= plan.
     * The tolerance is the layout / settings warning threshold (percent of the plan, with an absolute floor).
     */
    public static function inBand(float $plan, float $fact, string $band): ?bool
    {
        if ($band !== 'income' && $band !== 'cost') {
            return null;
        }
        $t = self::tolerance();
        $tol = max(abs($plan) * $t['warn'] / 100.0, $t['floor']);
        if ($band === 'income') {
            return $fact + $tol >= $plan;
        }
        return $fact <= $plan + $tol;
    }

    /**
     * Severity of a deviation: `ok` (within the warning threshold), `warn`, `crit` (beyond the critical threshold)
     * or null when the band has no direction.
     */
    public static function severity(float $plan, float $fact, string $band): ?string
    {
        if (self::inBand($plan, $fact, $band) === null) {
            return null;
        }
        if (self::inBand($plan, $fact, $band)) {
            return 'ok';
        }
        $t = self::tolerance();
        $bad = $band === 'income' ? $plan - $fact : $fact - $plan;
        $limit = max(abs($plan) * $t['crit'] / 100.0, $t['floor']);
        return $bad > $limit ? 'crit' : 'warn';
    }

    /**
     * Section of an article: its `section`, or the default by kind / behavior when empty or unknown to the layout.
     *
     * @param array<string,mixed> $a
     * @param list<string> $keys section keys of the layout
     */
    public static function sectionOf(array $a, array $keys = self::SECTION_KEYS): string
    {
        $kind = (string)($a['kind'] ?? '');
        if ($kind === 'rev') {
            return 'revenue';
        }
        $s = (string)($a['section'] ?? '');
        if ($s !== '' && $s !== 'revenue' && in_array($s, $keys, true)) {
            return $s;
        }
        if ($kind === 'capex' || $kind === 'own') {
            $def = 'below';
        } else {
            $def = (string)($a['behavior'] ?? '') === 'var' ? 'variable' : 'fixed';
        }
        if (in_array($def, $keys, true)) {
            return $def;
        }
        foreach ($keys as $k) {
            if ($k !== 'revenue') {
                return $k;
            }
        }
        return $def;
    }

    /**
     * Cost rows (anything with `kind` and `section`) grouped and ordered like the sheet: only non-empty sections
     * other than the revenue one.
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array{key:string,label:string,items:list<array<string,mixed>>}>
     */
    public static function sections(array $rows): array
    {
        $layout = self::layout('sections', $rows);
        $keys = array_column($layout['sections'], 'key');
        $groups = [];
        foreach ($rows as $a) {
            $groups[self::sectionOf($a, $keys)][] = $a;
        }
        $out = [];
        foreach ($layout['sections'] as $s) {
            if ($s['key'] === 'revenue' || empty($groups[$s['key']])) {
                continue;
            }
            $out[] = ['key' => $s['key'], 'label' => $s['label'], 'items' => $groups[$s['key']]];
        }
        return $out;
    }

    // ------------------------------------------------------------------ cells

    /**
     * Plan / fact cells per article per column. Plan = pct × base or an amount (of the month, split by `share`);
     * the base is the column's revenue plan (`cost_plan_base=target`) or its fact income (`fact_income`, started
     * columns only). Fact = DPS of the article's type. Then `budget.sheet.cells` may replace cells.
     *
     * Column descriptors: key, from / to (Y-m-d, inclusive), state, target (revenue plan of the column),
     * has_plan, lines (plan lines of the month by article id: mode, pct, amount), share (0..1, 1 for a month),
     * income (fact revenue of the column).
     *
     * @param list<array<string,mixed>> $columns
     * @param list<array<string,mixed>> $articles enabled articles
     * @param array<string,mixed> $ctx optional `ym`, `year`
     * @return array{cells:array<int,array<string,array<string,mixed>>>,income_base:array<string,float>}
     */
    public static function cells(string $scope, array $columns, array $articles, int $branchId = 0, array $ctx = []): array
    {
        $base = (string)BudgetSettings::get('cost_plan_base', ['scope' => $scope, 'branch_id' => $branchId]);
        $onIncome = $base === 'fact_income';
        $cells = [];
        $incomeBase = [];
        $colInfo = [];
        foreach ($columns as $c) {
            $key = (string)$c['key'];
            $future = (string)($c['state'] ?? '') === self::FUTURE;
            $income = $future ? 0.0 : (float)($c['income'] ?? 0.0);
            $target = (float)($c['target'] ?? 0.0);
            $planBase = $onIncome && !$future && $income > 0 ? $income : $target;
            $incomeBase[$key] = round($planBase, 2);
            $colInfo[] = [
                'key' => $key,
                'from' => (string)($c['from'] ?? ''),
                'to' => (string)($c['to'] ?? ''),
                'state' => (string)($c['state'] ?? ''),
                'has_plan' => !empty($c['has_plan']),
                'target' => $target,
                'income' => $income,
                'plan_base' => $planBase,
            ];
            if ($future && empty($c['has_plan'])) {
                continue;
            }
            $lines = is_array($c['lines'] ?? null) ? $c['lines'] : [];
            $share = isset($c['share']) ? (float)$c['share'] : 1.0;
            $facts = [];
            if (!$future) {
                $fromTs = self::dayTs((string)($c['from'] ?? ''));
                $toTs = self::dayTs((string)($c['to'] ?? ''), 1);
                if ($fromTs > 0 && $toTs > $fromTs) {
                    $facts = BudgetFact::byArticle($articles, $fromTs, $toTs, $branchId);
                }
            }
            foreach ($articles as $a) {
                $aid = (int)$a['id'];
                $line = $lines[$aid] ?? null;
                $plan = 0.0;
                $linePct = 0.0;
                if (is_array($line)) {
                    $linePct = (float)($line['pct'] ?? 0.0);
                    if ((string)($line['mode'] ?? 'pct') === 'amount') {
                        $plan = (float)($line['amount'] ?? 0.0) * $share;
                    } else {
                        $plan = $planBase * $linePct / 100.0;
                    }
                }
                $fact = $future ? null : round((float)($facts[$aid] ?? 0.0), 2);
                $cells[$aid][$key] = [
                    'plan' => round($plan, 2),
                    'fact' => $fact,
                    'plan_pct' => $planBase > 0 ? round(100.0 * $plan / $planBase, 2) : round($linePct, 2),
                    'fact_pct' => $fact === null || $income <= 0 ? null : round(100.0 * $fact / $income, 1),
                    'base' => round($planBase, 2),
                ];
            }
        }
        $payload = [
            'scope' => $scope,
            'ym' => (string)($ctx['ym'] ?? ''),
            'year' => (int)($ctx['year'] ?? 0),
            'branch_id' => $branchId,
            'columns' => $colInfo,
            'articles' => $articles,
            'cells' => $cells,
            'income_base' => $incomeBase,
        ];
        $out = EventBus::emit('budget.sheet.cells', $payload);
        if (is_array($out) && is_array($out['cells'] ?? null)) {
            $cells = $out['cells'];
        }
        if (is_array($out) && is_array($out['income_base'] ?? null)) {
            $incomeBase = [];
            foreach ($out['income_base'] as $k => $v) {
                $incomeBase[(string)$k] = (float)$v;
            }
        }
        return ['cells' => $cells, 'income_base' => $incomeBase];
    }

    // ------------------------------------------------------------------ blocks

    /**
     * Extra blocks of the sheet page / JSON: HTML blocks, data keys, extra meta rows (per column) and totals.
     * `$ctx`: scope, ym, mode, from, to, can_edit, branch_id, columns (list of column keys).
     *
     * @param array<string,mixed> $ctx
     * @return array{html:list<string>,data:array<string,mixed>,meta:list<array<string,mixed>>,totals:list<array<string,mixed>>}
     */
    public static function blocks(array $ctx): array
    {
        $payload = [
            'scope' => (string)($ctx['scope'] ?? ($ctx['mode'] ?? 'month')),
            'ym' => (string)($ctx['ym'] ?? ''),
            'mode' => (string)($ctx['mode'] ?? 'month'),
            'branch_id' => (int)($ctx['branch_id'] ?? 0),
            'params' => ['from' => (string)($ctx['from'] ?? ''), 'to' => (string)($ctx['to'] ?? '')],
            'can_edit' => !empty($ctx['can_edit']),
            'columns' => is_array($ctx['columns'] ?? null) ? $ctx['columns'] : [],
            'html' => [],
            'data' => [],
            'meta' => [],
            'totals' => [],
        ];
        $out = EventBus::emit('budget.sheet.blocks', $payload);
        if (!is_array($out)) {
            $out = $payload;
        }
        $html = [];
        foreach (is_array($out['html'] ?? null) ? $out['html'] : [] as $h) {
            if (is_string($h) && $h !== '') {
                $html[] = $h;
            }
        }
        return [
            'html' => $html,
            'data' => is_array($out['data'] ?? null) ? $out['data'] : [],
            'meta' => array_values(is_array($out['meta'] ?? null) ? $out['meta'] : []),
            'totals' => array_values(is_array($out['totals'] ?? null) ? $out['totals'] : []),
        ];
    }

    // ------------------------------------------------------------------ matrix

    /**
     * One table laid out like the plan/fact sheet: revenue first, then the sections of the layout (by article
     * `section`) each followed by its total, and the derived rows (marginal income, operating profit, net flow) at
     * the places the layout says. Every row has a cell per column and one for the whole range («year»); a cell is
     * plan and fact with their percent of the column's revenue. Columns that have not started and have no plan
     * have no cells; the total counts only started columns.
     *
     * Row: type (revenue|section|article|total|derived), key, label, band (income|cost|''), money (bool),
     * article_id, article_ids, code, kind, type_id, cells[column index] = ?{plan,fact,plan_pct,fact_pct},
     * year = ?{plan,fact,plan_pct,fact_pct}.
     *
     * @param list<array<string,mixed>> $months period rows (BudgetHistory)
     * @param list<array<string,mixed>> $articles enabled articles
     * @return list<array<string,mixed>>
     */
    public static function matrix(array $months, array $articles, int $branchId = 0, string $scope = 'year'): array
    {
        $articles = self::articlesFor($articles, $branchId);
        $layout = self::layout($scope, $articles);
        $keys = array_column($layout['sections'], 'key');
        $groups = [];
        foreach ($articles as $a) {
            $groups[self::sectionOf($a, $keys)][] = $a;
        }

        $unallocatedOn = (string)BudgetSettings::get('unallocated_row', ['scope' => $scope, 'branch_id' => $branchId]) !== 'off';
        $unallocatedHref = static function (string $from, string $to) use ($branchId): string {
            return BudgetFactLinks::unallocated($from, $to, $branchId);
        };
        // range of the started columns: the total («year») cell links to the DPS of all of it
        $rangeFrom = '';
        $rangeTo = '';
        foreach ($months as $m) {
            if ((string)($m['state'] ?? '') === self::FUTURE) {
                continue;
            }
            $f = (string)($m['span_from'] ?? '');
            $t = (string)($m['span_to'] ?? '');
            if ($f !== '' && ($rangeFrom === '' || $f < $rangeFrom)) {
                $rangeFrom = $f;
            }
            if ($t !== '' && $t > $rangeTo) {
                $rangeTo = $t;
            }
        }

        $isFuture = static function (array $m): bool {
            return (string)($m['state'] ?? '') === self::FUTURE;
        };
        $show = static function (array $m) use ($isFuture): bool {
            return !empty($m['has_plan']) || !$isFuture($m);
        };
        $planBaseOf = static function (array $m): float {
            return (float)($m['plan_base'] ?? $m['target'] ?? 0.0);
        };

        $articleCells = static function (array $a) use ($months): array {
            $aid = (int)$a['id'];
            $out = [];
            foreach ($months as $i => $m) {
                $c = $m['cells'][$aid] ?? null;
                if (!is_array($c)) {
                    $out[$i] = null;
                    continue;
                }
                $out[$i] = [
                    'plan' => (float)($c['plan'] ?? 0.0),
                    'fact' => isset($c['fact']) ? (float)$c['fact'] : null,
                    'plan_pct' => (float)($c['plan_pct'] ?? 0.0),
                    'fact_pct' => isset($c['fact_pct']) ? (float)$c['fact_pct'] : null,
                ];
            }
            return $out;
        };
        /** @param list<array<int,array<string,mixed>|null>> $lists */
        $sum = static function (array $lists) use ($months, $show, $isFuture): array {
            $out = [];
            foreach ($months as $i => $m) {
                $plan = 0.0;
                $fact = 0.0;
                $pp = 0.0;
                $any = false;
                foreach ($lists as $l) {
                    $c = $l[$i] ?? null;
                    if ($c === null) {
                        continue;
                    }
                    $any = true;
                    $plan += (float)$c['plan'];
                    $fact += (float)($c['fact'] ?? 0.0);
                    $pp += (float)$c['plan_pct'];
                }
                if (!$any || !$show($m)) {
                    $out[$i] = null;
                    continue;
                }
                $future = $isFuture($m);
                $inc = (float)($m['income'] ?? 0.0);
                $out[$i] = [
                    'plan' => round($plan, 2),
                    'fact' => $future ? null : round($fact, 2),
                    'plan_pct' => round($pp, 2),
                    'fact_pct' => $future || $inc <= 0 ? null : round(100.0 * $fact / $inc, 1),
                ];
            }
            return $out;
        };
        /** Revenue minus the given cost groups. @param list<array<int,array<string,mixed>|null>> $subs */
        $derive = static function (array $subs) use ($months, $isFuture, $show, $sum, $planBaseOf): array {
            $s = $sum($subs);
            $out = [];
            foreach ($months as $i => $m) {
                if (!$show($m)) {
                    $out[$i] = null;
                    continue;
                }
                $future = $isFuture($m);
                $inc = (float)($m['income'] ?? 0.0);
                $c = $s[$i] ?? ['plan' => 0.0, 'fact' => 0.0, 'plan_pct' => 0.0];
                $pb = $planBaseOf($m);
                $plan = $pb - (float)$c['plan'];
                $fact = $future ? null : $inc - (float)($c['fact'] ?? 0.0);
                $out[$i] = [
                    'plan' => round($plan, 2),
                    'fact' => $fact === null ? null : round($fact, 2),
                    'plan_pct' => $pb > 0 ? round(100.0 - (float)$c['plan_pct'], 2) : 0.0,
                    'fact_pct' => $future || $inc <= 0 ? null : round(100.0 * (float)$fact / $inc, 1),
                ];
            }
            return $out;
        };
        $row = static function (string $type, string $key, string $label, array $cells, string $band, bool $money = false, int $articleId = 0, array $articleIds = [], array $extra = []) use ($months, $isFuture): array {
            $plan = 0.0;
            $fact = 0.0;
            $inc = 0.0;
            $any = false;
            foreach ($cells as $i => $c) {
                if ($c === null || $isFuture($months[$i])) {
                    continue;
                }
                $any = true;
                $plan += (float)$c['plan'];
                $fact += (float)($c['fact'] ?? 0.0);
                $inc += (float)($months[$i]['income'] ?? 0.0);
            }
            return array_merge([
                'type' => $type,
                'key' => $key,
                'label' => $label,
                'band' => $band,
                'money' => $money,
                'article_id' => $articleId,
                // the articles a total row adds up (their DPS are behind its fact)
                'article_ids' => $articleIds !== [] ? array_values($articleIds) : ($articleId > 0 ? [$articleId] : []),
                'cells' => $cells,
                'year' => $any ? [
                    'plan' => round($plan, 2),
                    'fact' => round($fact, 2),
                    'plan_pct' => $inc > 0 ? round(100.0 * $plan / $inc, 1) : 0.0,
                    'fact_pct' => $inc > 0 ? round(100.0 * $fact / $inc, 1) : null,
                ] : null,
            ], $extra);
        };
        $sectionRow = static function (string $key, string $label): array {
            return [
                'type' => 'section',
                'key' => $key,
                'section' => $key,
                'label' => $label,
                'cells' => [],
                'year' => null,
                'band' => '',
                'money' => false,
                'article_id' => 0,
                'article_ids' => [],
            ];
        };
        $rows = [];
        /** Article rows of a section; returns the cell lists for the total. */
        $block = static function (array $items, string $key, string $band) use ($articleCells, $row, &$rows): array {
            $lists = [];
            foreach ($items as $a) {
                $cells = $articleCells($a);
                $lists[] = $cells;
                $rows[] = $row('article', $key . ':' . (string)$a['code'], (string)$a['name'], $cells, $band, false, (int)$a['id'], [], [
                    'code' => (string)$a['code'],
                    'kind' => (string)$a['kind'],
                    'type_id' => (int)($a['type_id'] ?? 0),
                    'section' => $key,
                ]);
            }
            return $lists;
        };
        $ids = static function (array $items): array {
            return array_map(static function (array $a): int {
                return (int)$a['id'];
            }, $items);
        };

        // revenue: the total, then the revenue articles
        $revenue = [];
        foreach ($months as $i => $m) {
            $revenue[$i] = $show($m) ? [
                'plan' => (float)($m['target'] ?? 0.0),
                'fact' => $isFuture($m) ? null : (float)($m['income'] ?? 0.0),
                'plan_pct' => 100.0,
                'fact_pct' => null,
            ] : null;
        }
        $revLabel = $layout['labels']['revenue'] ?? t('budget.sheet.revenue_total');
        $rows[] = $row('revenue', 'revenue', $revLabel, $revenue, 'income', true, 0, $ids($groups['revenue'] ?? []));
        $block($groups['revenue'] ?? [], 'revenue', 'income');

        $emitted = [];
        $emitDerived = static function (string $after, array $sectionSums) use ($layout, $derive, $row, &$rows, &$emitted): void {
            foreach ($layout['derived'] as $d) {
                if ($d['after'] !== $after || isset($emitted[$d['key']])) {
                    continue;
                }
                $emitted[$d['key']] = true;
                $subs = [];
                foreach ($d['subtract'] as $k) {
                    if (isset($sectionSums[$k])) {
                        $subs[] = $sectionSums[$k];
                    }
                }
                $rows[] = $row('derived', $d['key'], $d['label'], $derive($subs), 'income');
            }
        };
        /**
         * Cells of the «unallocated» row: plan 0, fact = expenses no article covers (period `unallocated`); null (row
         * hidden) when the setting is off or no started column has such a fact.
         *
         * @return array<int,array<string,mixed>|null>|null
         */
        $unallocatedCells = static function () use ($months, $show, $isFuture, $unallocatedOn, $unallocatedHref): ?array {
            if (!$unallocatedOn) {
                return null;
            }
            $out = [];
            $any = false;
            foreach ($months as $i => $m) {
                if (!$show($m)) {
                    $out[$i] = null;
                    continue;
                }
                $fact = $isFuture($m) ? null : round((float)($m['unallocated'] ?? 0.0), 2);
                $inc = (float)($m['income'] ?? 0.0);
                $out[$i] = [
                    'plan' => 0.0,
                    'fact' => $fact,
                    'plan_pct' => 0.0,
                    'fact_pct' => $fact === null || $inc <= 0 ? null : round(100.0 * $fact / $inc, 1),
                ];
                if ($fact !== null && abs($fact) >= 0.005) {
                    $any = true;
                    $href = $unallocatedHref((string)($m['span_from'] ?? ''), (string)($m['span_to'] ?? ''));
                    if ($href !== '') {
                        $out[$i]['href'] = $href;
                    }
                }
            }
            return $any ? $out : null;
        };
        /** @var array<string,array<int,array<string,mixed>|null>> $sectionSums */
        $sectionSums = [];
        $emitDerived('revenue', $sectionSums);
        foreach ($layout['sections'] as $s) {
            $key = $s['key'];
            if ($key === 'revenue') {
                continue;
            }
            if ($key === self::UNALLOCATED) {
                $uCells = $unallocatedCells();
                if ($uCells !== null) {
                    $sectionSums[$key] = $uCells;
                    $uRow = $row('unallocated', $s['total_key'], $s['total_label'], $uCells, $s['band'], false, 0, [], ['section' => $key]);
                    if ($uRow['year'] !== null && $rangeFrom !== '' && $rangeTo !== '') {
                        $href = $unallocatedHref($rangeFrom, $rangeTo);
                        if ($href !== '') {
                            $uRow['year']['href'] = $href;
                        }
                    }
                    $rows[] = $uRow;
                }
                $emitDerived($key, $sectionSums);
                continue;
            }
            $items = $groups[$key] ?? [];
            if ($items !== []) {
                $rows[] = $sectionRow($key, $s['label']);
                $sectionSums[$key] = $sum($block($items, $key, $s['band']));
                $rows[] = $row('total', $s['total_key'], $s['total_label'], $sectionSums[$key], $s['band'], false, 0, $ids($items), ['section' => $key]);
            }
            $emitDerived($key, $sectionSums);
        }
        // derived rows that point to a section the layout does not have still belong to the sheet
        foreach ($layout['derived'] as $d) {
            if (!isset($emitted[$d['key']])) {
                $emitDerived($d['after'], $sectionSums);
            }
        }
        return $rows;
    }

    /**
     * Enabled articles visible at a branch level: the articles planned on the network level only (`scope=network`)
     * are hidden for a branch.
     *
     * @param list<array<string,mixed>> $articles
     * @return list<array<string,mixed>>
     */
    public static function articlesFor(array $articles, int $branchId): array
    {
        if ($branchId <= 0) {
            return array_values($articles);
        }
        $out = [];
        foreach ($articles as $a) {
            if ((string)($a['scope'] ?? 'any') === 'network') {
                continue;
            }
            $out[] = $a;
        }
        return $out;
    }

    // ------------------------------------------------------------------ JSON wrappers (agents / pages)

    /**
     * Month plan/fact as flat rows: a thin wrapper over BudgetHistory::month().
     *
     * @return array{period_ym:string,branch_id:int,plan_revenue:float,fact_revenue:float,delta_revenue:float,rows:list<array<string,mixed>>}
     */
    public static function monthSheet(string $periodYm, int $branchId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            $periodYm = date('Y-m');
        }
        $h = BudgetHistory::month($periodYm, $branchId);
        $planRev = (float)$h['plan_revenue'];
        $factRev = (float)$h['fact_revenue'];
        return [
            'period_ym' => $periodYm,
            'branch_id' => $branchId,
            'plan_revenue' => $planRev,
            'fact_revenue' => $factRev,
            'delta_revenue' => $factRev - $planRev,
            'unallocated' => (float)($h['unallocated'] ?? 0.0),
            'rows' => self::legacyRows((array)$h['sheet'], (array)$h['periods'], (array)$h['columns'], false),
        ];
    }

    /**
     * Week plan/fact columns for a month: a thin wrapper over BudgetHistory::weeks().
     *
     * @return array{period_ym:string,branch_id:int,weeks:list<array{week_start:string,label:string,days:int,from:string,to:string}>,plan_revenue:float,fact_revenue:float,delta_revenue:float,rows:list<array<string,mixed>>}
     */
    public static function weekSheet(string $periodYm, int $branchId = 0): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $periodYm)) {
            $periodYm = date('Y-m');
        }
        $h = BudgetHistory::weeks($periodYm, $branchId);
        $days = [];
        foreach (BudgetPeriods::weeksInMonth($periodYm, BudgetPeriods::basis(null, ['ym' => $periodYm, 'branch_id' => $branchId])) as $w) {
            $days[(string)$w['week_start']] = (int)$w['days'];
        }
        $weeks = [];
        foreach ((array)$h['columns'] as $c) {
            $weeks[] = [
                'week_start' => (string)$c['key'],
                'label' => (string)$c['label'],
                'days' => (int)($days[(string)$c['key']] ?? 0),
                'from' => (string)($c['from'] ?? ''),
                'to' => (string)($c['to'] ?? ''),
            ];
        }
        $planRev = (float)$h['plan_revenue'];
        $factRev = (float)$h['fact_revenue'];
        return [
            'period_ym' => $periodYm,
            'branch_id' => $branchId,
            'weeks' => $weeks,
            'plan_revenue' => $planRev,
            'fact_revenue' => $factRev,
            'delta_revenue' => $factRev - $planRev,
            'unallocated' => (float)($h['unallocated'] ?? 0.0),
            'rows' => self::legacyRows((array)$h['sheet'], (array)$h['periods'], (array)$h['columns'], true),
        ];
    }

    /**
     * Matrix rows → flat rows with money totals over the columns (plan_amount, fact_amount, plan_pct, fact_pct,
     * delta_amount, delta_pct, in_band, moves_href); `cells` keyed by column key when `$withCells`.
     *
     * @param list<array<string,mixed>> $sheet
     * @param list<array<string,mixed>> $periods
     * @param list<array<string,mixed>> $columns
     * @return list<array<string,mixed>>
     */
    private static function legacyRows(array $sheet, array $periods, array $columns, bool $withCells): array
    {
        $planBase = 0.0;
        $planRev = 0.0;
        $factRev = 0.0;
        $from = '';
        $to = '';
        foreach ($periods as $p) {
            $planBase += (float)($p['plan_base'] ?? $p['target'] ?? 0.0);
            $planRev += (float)($p['target'] ?? 0.0);
            $factRev += (float)($p['income'] ?? 0.0);
        }
        foreach ($columns as $c) {
            $f = (string)($c['from'] ?? '');
            $t = (string)($c['to'] ?? '');
            if ($f !== '' && ($from === '' || $f < $from)) {
                $from = $f;
            }
            if ($t !== '' && $t > $to) {
                $to = $t;
            }
        }
        $out = [];
        foreach ($sheet as $r) {
            $type = (string)$r['type'];
            if ($type === 'section') {
                $out[] = [
                    'row_kind' => 'section',
                    'section' => (string)$r['key'],
                    'label' => (string)$r['label'],
                    'bold' => true,
                    'article_id' => 0,
                    'code' => '',
                    'kind' => '',
                    'plan_amount' => null,
                    'fact_amount' => null,
                    'plan_pct' => null,
                    'fact_pct' => null,
                    'delta_amount' => null,
                    'delta_pct' => null,
                ];
                continue;
            }
            $plan = 0.0;
            $fact = 0.0;
            $cells = [];
            foreach ((array)$r['cells'] as $i => $c) {
                $key = (string)($columns[$i]['key'] ?? $i);
                if ($c === null) {
                    continue;
                }
                $plan += (float)$c['plan'];
                $fact += (float)($c['fact'] ?? 0.0);
                $cells[$key] = [
                    'plan' => (float)$c['plan'],
                    'fact' => (float)($c['fact'] ?? 0.0),
                    'plan_pct' => (float)$c['plan_pct'],
                    'fact_pct' => (float)($c['fact_pct'] ?? 0.0),
                    'in_band' => $c['fact'] === null ? null : self::inBand((float)$c['plan'], (float)$c['fact'], (string)$r['band']),
                ];
            }
            $base = $type === 'revenue' ? $planRev : $planBase;
            $planPct = $base > 0 ? round(100.0 * $plan / $base, 1) : 0.0;
            $factPct = $factRev > 0 ? round(100.0 * $fact / $factRev, 1) : 0.0;
            $line = [
                'row_kind' => $type === 'revenue' ? 'revenue' : ($type === 'article' ? 'article' : $type),
                'label' => (string)$r['label'],
                'bold' => $type !== 'article',
                'article_id' => (int)($r['article_id'] ?? 0),
                'code' => (string)($r['code'] ?? ''),
                'kind' => (string)($r['kind'] ?? ''),
                'band' => (string)$r['band'],
                'type_id' => (int)($r['type_id'] ?? 0),
                'moves_href' => (string)($r['year']['href'] ?? '') ?: BudgetFactLinks::sheetCell($type, array_map('intval', (array)($r['article_ids'] ?? [])), $from, $to),
                'plan_amount' => $plan,
                'fact_amount' => $fact,
                'plan_pct' => $planPct,
                'fact_pct' => $factPct,
                'delta_amount' => $fact - $plan,
                'delta_pct' => round($factPct - $planPct, 1),
                'in_band' => self::inBand($plan, $fact, (string)$r['band']),
            ];
            if ($withCells) {
                $line['cells'] = $cells;
            }
            $out[] = $line;
        }
        return $out;
    }

    // ------------------------------------------------------------------ helpers

    /** Unix time of a Y-m-d day start; `$plusDays` shifts it (1 = exclusive end of an inclusive date). */
    private static function dayTs(string $date, int $plusDays = 0): int
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return 0;
        }
        $mod = $plusDays !== 0 ? ' ' . ($plusDays > 0 ? '+' : '') . $plusDays . ' days' : '';
        return (int)strtotime($date . ' 00:00:00' . $mod);
    }

    /** @param array<string,mixed> $ctx */
    private static function numSetting(string $key, array $ctx, float $default): float
    {
        $v = BudgetSettings::get($key, $ctx);
        return is_numeric($v) ? max(0.0, (float)$v) : $default;
    }
}
