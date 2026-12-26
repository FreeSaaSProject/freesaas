<?php
declare(strict_types=1);

/**
 * Allowlisted datasets / fields / joins for KPI JSON recipes.
 * Product datasets come from EventBus bi.datasets (owning modules). BI keeps no product tables.
 */
final class BiDatasetCatalog
{
    /** @var list<array<string,mixed>>|null */
    private static $cache = null;

    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * Full legend payload for agents + constructor sidebar.
     *
     * @return array<string,mixed>
     */
    public static function legend(): array
    {
        $coreDerive = [
            'join_frame', 'filter', 'select', 'compute',
            'group_by', 'aggs', 'compute_after', 'having', 'window', 'sort', 'limit',
        ];
        $contribIds = class_exists('BiDeriveRegistry', false) ? BiDeriveRegistry::ids() : [];
        $deriveSteps = array_values(array_unique(array_merge($contribIds, $coreDerive)));

        $legend = [
            'v' => 1,
            'agent_howto' => [
                'Surface A (agent_token): GET /agent/bi/legend|families|family?id= ; POST /agent/bi/family/validate|save|delete ; POST /agent/bi/run',
                'Surface B (bi.manage session): GET /bi /bi/legend /bi/families/{id} ; POST /bi/families/new action=validate|save ; POST /bi/work action=run',
                'Draft recipe JSON (plain-text titles/labels/text.body; no HTML in text)',
                'Validate then save — shipped id = DB override in base_bi_family_defs',
                'Run: read report.sections (section_summary is a skim); hrefs in links[] / metric_items[].link / point_links for drill-down',
                'Shares stay Surface B (POST /bi/shares); guest shares never expose outbound links',
                'Datasets and domain derive steps are contributed by enabled modules (EventBus bi.datasets / bi.derive_steps / bi.recipes).',
                'Outbound links: only targets from legend.link_targets (never free-form URLs). See design_guide.',
            ],
            'design_guide' => [
                'Lead with a metrics row (3–4 KPIs, width full) using compare+good for deltas and optional spark',
                'One hero chart at width full (line/area/bar); put detail charts at half/third beside each other',
                'Tables last; use format int|money|dec1 and bar/heat for scanability',
                'Pick chart_type for the story: trend=line/area, compare categories=bar, share=pie/doughnut, stages=funnel, score=gauge, matrix=heatmap, flow=sankey, composition=treemap',
                'Keep ≤5–6 series on one chart; dual y_axis only when units differ',
                'Add links[] / column link / chart link so presenters can open the source list in a new tab',
                'period:prev or period:prev_year on queries for compare frames — do not invent SQL',
            ],
            'agent_ops_surface_a' => [
                'bi.agent.legend',
                'bi.agent.families',
                'bi.agent.family.get',
                'bi.agent.family.validate',
                'bi.agent.family.save',
                'bi.agent.family.delete',
                'bi.agent.run',
            ],
            'recipe_shape' => [
                'v' => 1,
                'id' => 'snake_case id',
                'title' => 'plain human title (not i18n key)',
                'requires' => ['dataset ids that must be available'],
                'controls' => [
                    ['type' => 'period', 'grain' => true],
                    ['type' => 'select', 'param' => 'id_operator', 'label' => 'bi.run.operator', 'options' => 'staff', 'filter' => 'operator', 'empty' => 'all'],
                ],
                'queries' => [['as' => 'frame', 'from' => 'dataset', 'join' => [], 'where' => [], 'select' => [], 'group_by' => [], 'order_by' => [], 'limit' => 500]],
                'derive' => [['as' => 'out', 'from' => 'frame', 'join_frame' => null, 'filter' => null, 'compute' => [], 'group_by' => [], 'aggs' => [], 'compute_after' => [], 'having' => null, 'sort' => []]],
                'sections' => [
                    ['type' => 'metrics|table|pivot|text|chart', 'title' => 'plain', 'width' => 'full|half|third', 'from' => 'frame', 'columns' => [['id' => 'col', 'label' => 'plain', 'format' => 'int|money|dec1|pct|user_badge', 'bar' => true, 'heat' => true, 'link' => ['target' => 'procedures.list', 'params' => []]]], 'items' => [['label' => 'KPI', 'from' => 'frame', 'field' => 'n', 'compare' => ['from' => 'prev', 'field' => 'n'], 'good' => 'up|down', 'spark' => ['from' => 'daily', 'field' => 'n'], 'link' => ['target' => 'procedures.list']]], 'body' => 'plain text only', 'chart_type' => 'line|bar|doughnut|area|pie|funnel|radar|gauge|heatmap|treemap|sankey', 'x' => 'label_field', 'series' => [['field' => 'n', 'label' => 'plain', 'y_axis' => 'left|right', 'color' => '#4285f4']], 'options' => ['stacked' => false, 'smooth' => true, 'show_values' => false, 'height' => 's|m|l', 'palette' => 'default|ocean|sunset|forest'], 'links' => [['target' => 'procedures.list', 'label' => 'Open', 'params' => ['date_from' => ['period' => 'start'], 'date_to' => ['period' => 'end']]]]],
                ],
            ],
            'datasets' => self::datasets(),
            'expr_ops' => self::exprOps(),
            'compare_ops' => ['=', '!=', '>', '>=', '<', '<=', 'in', 'not_in'],
            'aggs' => ['count', 'sum', 'avg', 'min', 'max', 'count_distinct'],
            'group_aggs' => [
                'count', 'count_where', 'count_distinct', 'sum', 'avg', 'min', 'max',
                'first', 'join', 'join_where', 'collect',
            ],
            'window_fns' => ['rank', 'row_number', 'dense_rank'],
            'section_types' => ['metrics', 'table', 'pivot', 'text', 'chart'],
            'section_layout' => ['width' => ['full', 'half', 'third']],
            'chart_types' => class_exists('BiRecipeEngine', false) ? BiRecipeEngine::chartTypes() : ['line', 'bar', 'doughnut', 'area', 'pie', 'funnel', 'radar', 'gauge', 'heatmap', 'treemap', 'sankey'],
            'chart_y_axes' => ['left', 'right'],
            'chart_options' => ['stacked', 'horizontal', 'smooth', 'show_values', 'height', 'palette', 'color_by', 'color_field', 'target'],
            'chart_palettes' => ['default', 'ocean', 'sunset', 'forest'],
            'pivot_grains' => ['month_to_date', 'days_in_month'],
            'derive_steps' => $deriveSteps,
            'join_frame_types' => ['left', 'inner', 'cross'],
            'join_frame_range' => [
                'left' => 'timestamp field on left rows',
                'start' => 'window_start on right',
                'end' => 'window_end on right',
                'note' => 'Applied after equality keys (left/right or on[])',
            ],
            'engine_opts' => [
                'join_group_fuse' => 'join-only derive followed by group_by (sole consumer) is fused; join product is not materialised',
                'streaming_aggs' => 'group_by accumulates without storing member row lists',
                'badge' => 'expr badge(user_id) → safe token; ReportRenderer expands via UsersRepository::badgeHtml. Column format user_badge + user_field also supported',
                'contrib' => 'Product datasets/recipes/derive/link targets via EventBus bi.datasets, bi.recipes, bi.derive_steps, bi.link_targets',
                'period_markers' => 'query having value {"period":"start"|"end"} injects run bounds (same format as dataset period_kind); use with period:false + GROUP BY for first-in-period',
                'privacy' => 'recipe {"privacy":{"k_min":5,"subject":"id_user","k_field":"clients"}}: every frame a section reads must carry k_field (count_distinct of the subject per group) and no per-person column; rows with k_field < k are dropped; pivot sections not allowed; instance floor [bi] k_min_floor',
                'month_diff' => 'expr {"month_diff":[a,b]} = whole calendar months from b to a (cohort offset); where values accept {"period":"start"|"end"} like having',
                'period_shift' => 'query period:prev (previous month/year by grain) or period:prev_year for YoY compare frames',
                'select_bucket' => 'select {"bucket":"day|week|month|quarter|year","field":"dtstart","as":"month_start"} → SQL period start (unix or Y-m-d); group_by the alias',
                'when' => 'queries/derive/sections may set when:{grain:"month"|"year"} to match ReportParams.grain',
                'pct_of' => 'metrics items / table columns / chart series: pct_of="base_field" or {from,field} (metrics). Shows value as % of base. Chart: keep absolute + tooltip %, or as_pct:true to plot 0–100',
                'links' => 'sections.links[] / metrics.items[].link / columns[].link / chart.link — target must be in link_targets; params values: literal | {period:start|end} | {param:id_operator} | {field:col}. Opens target=_blank. Hidden on guest shares.',
            ],
            'link_targets' => class_exists('BiLinkTargets', false) ? BiLinkTargets::legend() : [],
            'link_value_kinds' => [
                'literal' => 'string|number as-is',
                'period' => '{"period":"start"|"end"} → Y-m-d of run bounds',
                'param' => '{"param":"id_operator|id_admin|id_good|year|month|…"} from run filters',
                'field' => '{"field":"col"} from the section row (table/chart point); not on section-level links[]',
            ],
            'column_formats' => ['user_badge', 'int', 'money', 'dec1', 'pct'],
            'run_params' => [
                'year', 'month', 'grain', 'dayshow',
                'id_operator', 'id_admin', 'id_good',
                'id_branch', 'id_account', 'id_source', 'id_result', 'id_poll',
                'variant',
                'id_* (open convention for dataset filters)',
            ],
            'controls' => [
                'optional recipe.controls[] — when absent, legacy UI = period + operator/admin/product',
                'types' => ['period', 'select', 'checkbox'],
                'select' => [
                    'param' => 'id_operator|id_branch|…',
                    'label' => 'i18n key or plain',
                    'options' => 'staff|admins|products|branches|accounts|sources|module.source (EventBus bi.filter_options)',
                    'filter' => 'dataset filters short-key (operator, branch, …)',
                    'empty' => 'all|none',
                ],
                'embed' => 'BiPanel::run|html|render($familyId, $params) — hard-require bi in consumer module.json',
            ],
            'period_grains' => ['month', 'year'],
            'text_rules' => 'sections type=text body = plain UTF-8 (no HTML/PHP/event handlers); escaped on render via e_nl. badge tokens are expanded to user-badge HTML',
            'examples' => self::examples(),
            'ops' => [
                'bi.families.list',
                'bi.legend',
                'bi.family.get',
                'bi.family.validate',
                'bi.family.save',
                'bi.family.delete',
                'bi.report.run',
                'bi.share.list',
                'bi.share.create',
                'bi.share.revoke',
            ],
        ];

        if (class_exists('BiDeriveRegistry', false)) {
            foreach (BiDeriveRegistry::legendMeta() as $id => $meta) {
                $legend[$id] = $meta;
            }
        }

        return $legend;
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function datasets(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $payload = EventBus::emit('bi.datasets', ['datasets' => []]);
        $list = is_array($payload['datasets'] ?? null) ? $payload['datasets'] : [];
        $byId = [];
        $order = [];
        foreach ($list as $ds) {
            if (!is_array($ds)) {
                continue;
            }
            $id = trim((string)($ds['id'] ?? ''));
            if ($id === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
                throw new RuntimeException('bi.datasets: invalid id');
            }
            $module = (string)($ds['requires_module'] ?? $ds['module'] ?? '');
            if (isset($byId[$id])) {
                // Same module may enrich (replace) its own dataset; different module = conflict.
                $prevMod = (string)($byId[$id]['requires_module'] ?? '');
                if ($module !== '' && $prevMod !== '' && $module !== $prevMod) {
                    throw new RuntimeException(
                        'bi.datasets conflict: ' . $id . ' (' . $prevMod . ' vs ' . $module . ')'
                    );
                }
                $byId[$id] = self::normalizeDataset($ds);
                continue;
            }
            $byId[$id] = self::normalizeDataset($ds);
            $order[] = $id;
        }
        $out = [];
        foreach ($order as $id) {
            $out[] = $byId[$id];
        }
        self::$cache = $out;
        return self::$cache;
    }

    /**
     * Build a dataset definition for contrib listeners (public helper).
     *
     * @param array<string,mixed> $extra
     * @return array<string,mixed>
     */
    public static function define(string $id, string $label, string $table, string $module, array $extra): array
    {
        return self::normalizeDataset(array_merge([
            'id' => $id,
            'label' => $label,
            'requires_table' => $table,
            'requires_module' => $module,
        ], $extra));
    }

    /**
     * @param array<string,mixed> $ds
     * @return array<string,mixed>
     */
    private static function normalizeDataset(array $ds): array
    {
        $table = (string)($ds['requires_table'] ?? '');
        $ds['available'] = $table !== '' && Database::tableExists($table);
        if (!isset($ds['fields']) || !is_array($ds['fields'])) {
            $ds['fields'] = [];
        }
        if (!isset($ds['joins']) || !is_array($ds['joins'])) {
            $ds['joins'] = [];
        }
        if (!isset($ds['filters']) || !is_array($ds['filters'])) {
            $ds['filters'] = [];
        }
        return $ds;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function get(string $id): ?array
    {
        foreach (self::datasets() as $ds) {
            if ($ds['id'] === $id) {
                return self::closed($ds) ? null : $ds;
            }
        }
        return null;
    }

    /** Reports must not hand an external model the data its tools are closed from. */
    public static function closed(array $ds): bool
    {
        return class_exists('OAuthOpScope', false) && method_exists('OAuthOpScope', 'closedInTurn') && OAuthOpScope::closedInTurn((string)($ds['requires_module'] ?? ''));
    }

    public static function isReady(string $id): bool
    {
        $ds = self::get($id);
        if ($ds === null) {
            return false;
        }
        return Database::tableExists((string)$ds['requires_table']);
    }

    /**
     * Resolve physical column for a logical field (schema-aware alts).
     */
    public static function resolveColumn(array $dataset, string $fieldId): ?string
    {
        foreach ($dataset['fields'] as $f) {
            if (($f['id'] ?? '') !== $fieldId) {
                continue;
            }
            $primary = (string)($f['col'] ?? '');
            $table = (string)$dataset['requires_table'];
            if ($primary !== '' && self::columnExists($table, $primary)) {
                return $primary;
            }
            $alts = is_array($f['schema_alt'] ?? null) ? $f['schema_alt'] : [];
            foreach ($alts as $alt) {
                if (self::columnExists($table, (string)$alt)) {
                    return (string)$alt;
                }
            }
            return $primary !== '' ? $primary : null;
        }
        return null;
    }

    /**
     * @return array<string,mixed>|null
     */
    public static function fieldMeta(array $dataset, string $fieldId): ?array
    {
        foreach ($dataset['fields'] as $f) {
            if (($f['id'] ?? '') === $fieldId) {
                return $f;
            }
        }
        return null;
    }

    /**
     * Allowed join from $fromId to $toId matching left/right logical fields.
     *
     * @return array{dataset:string,left:string,right:string}|null
     */
    public static function findJoin(string $fromId, string $toId, string $left, string $right): ?array
    {
        $ds = self::get($fromId);
        if ($ds === null) {
            return null;
        }
        foreach ($ds['joins'] as $j) {
            if (($j['dataset'] ?? '') === $toId
                && ($j['left'] ?? '') === $left
                && ($j['right'] ?? '') === $right
            ) {
                return $j;
            }
        }
        return null;
    }

    /**
     * @return list<string>
     */
    public static function exprOps(): array
    {
        return [
            'add', 'sub', 'mul', 'div',
            'eq', 'neq', 'gt', 'gte', 'lt', 'lte',
            'and', 'or', 'not',
            'if', 'coalesce', 'nullif',
            'min', 'max', 'floor', 'round', 'concat', 'in',
            'date_label', 'day_start', 'day_label', 'month_start', 'month_label', 'month_diff', 'format_ts', 'acronym', 'badge',
            'field', 'lit',
        ];
    }

    /**
     * @return list<array<string,mixed>>
     */
    public static function examples(): array
    {
        return [
            [
                'name' => 'demo_metrics',
                'recipe' => [
                    'v' => 1,
                    'id' => 'demo_metrics',
                    'title' => 'Demo metrics',
                    'requires' => ['procedures'],
                    'queries' => [
                        [
                            'as' => 'proc_stats',
                            'from' => 'procedures',
                            'where' => [
                                ['field' => 'summ', 'op' => '>', 'value' => 0],
                                ['field' => 'enabled', 'op' => '>', 'value' => 0],
                            ],
                            'select' => [
                                ['agg' => 'count', 'as' => 'procs'],
                                ['agg' => 'sum', 'field' => 'summ', 'as' => 'revenue'],
                            ],
                        ],
                        [
                            'as' => 'guest_stats',
                            'from' => 'guests',
                            'select' => [
                                ['agg' => 'count', 'as' => 'guests'],
                            ],
                        ],
                    ],
                    'derive' => [],
                    'sections' => [
                        [
                            'type' => 'metrics',
                            'title' => 'Summary',
                            'items' => [
                                ['label' => 'Procedures', 'from' => 'proc_stats', 'field' => 'procs'],
                                ['label' => 'Revenue', 'from' => 'proc_stats', 'field' => 'revenue'],
                                ['label' => 'Guests', 'from' => 'guest_stats', 'field' => 'guests'],
                            ],
                        ],
                        [
                            'type' => 'text',
                            'title' => 'Note',
                            'body' => 'Plain-text note for readers (no HTML).',
                        ],
                    ],
                ],
            ],
            [
                'name' => 'by_admin_table',
                'recipe' => [
                    'v' => 1,
                    'id' => 'by_admin',
                    'title' => 'By admin',
                    'requires' => ['procedures'],
                    'queries' => [
                        [
                            'as' => 'by_admin',
                            'from' => 'procedures',
                            'join' => [
                                ['dataset' => 'users_staff', 'left' => 'id_admin', 'right' => 'id'],
                            ],
                            'where' => [
                                ['field' => 'summ', 'op' => '>', 'value' => 0],
                                ['field' => 'enabled', 'op' => '>', 'value' => 0],
                            ],
                            'group_by' => ['id_admin', 'admin_name'],
                            'select' => [
                                ['field' => 'id_admin'],
                                ['field' => 'users_staff.name', 'as' => 'admin_name'],
                                ['agg' => 'count', 'as' => 'procs'],
                                ['agg' => 'sum', 'field' => 'summ', 'as' => 'revenue'],
                            ],
                            'order_by' => [['field' => 'revenue', 'dir' => 'desc']],
                            'limit' => 200,
                        ],
                    ],
                    'derive' => [
                        [
                            'as' => 'rated',
                            'from' => 'by_admin',
                            'select' => ['*'],
                            'window' => [
                                [
                                    'fn' => 'rank',
                                    'order_by' => [['field' => 'revenue', 'dir' => 'desc']],
                                    'as' => 'rank_rev',
                                ],
                            ],
                            'compute' => [
                                [
                                    'as' => 'rev_per_proc',
                                    'expr' => [
                                        'div' => [
                                            ['field' => 'revenue'],
                                            ['nullif' => [['field' => 'procs'], ['lit' => 0]]],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'sections' => [
                        [
                            'type' => 'table',
                            'title' => 'By admin',
                            'from' => 'rated',
                            'columns' => ['rank_rev', 'admin_name', 'procs', 'revenue', 'rev_per_proc'],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'showcase_dashboard',
                'recipe' => [
                    'v' => 1,
                    'id' => 'showcase_dashboard',
                    'title' => 'Showcase dashboard',
                    'requires' => ['procedures'],
                    'queries' => [
                        [
                            'as' => 'now',
                            'from' => 'procedures',
                            'where' => [
                                ['field' => 'summ', 'op' => '>', 'value' => 0],
                                ['field' => 'enabled', 'op' => '>', 'value' => 0],
                            ],
                            'select' => [
                                ['agg' => 'count', 'as' => 'procs'],
                                ['agg' => 'sum', 'field' => 'summ', 'as' => 'revenue'],
                            ],
                        ],
                        [
                            'as' => 'prev',
                            'from' => 'procedures',
                            'period' => 'prev',
                            'where' => [
                                ['field' => 'summ', 'op' => '>', 'value' => 0],
                                ['field' => 'enabled', 'op' => '>', 'value' => 0],
                            ],
                            'select' => [
                                ['agg' => 'count', 'as' => 'procs'],
                                ['agg' => 'sum', 'field' => 'summ', 'as' => 'revenue'],
                            ],
                        ],
                        [
                            'as' => 'daily',
                            'from' => 'procedures',
                            'where' => [
                                ['field' => 'summ', 'op' => '>', 'value' => 0],
                                ['field' => 'enabled', 'op' => '>', 'value' => 0],
                            ],
                            'group_by' => ['day_start'],
                            'select' => [
                                ['bucket' => 'month', 'field' => 'dtstart', 'as' => 'day_start'],
                                ['agg' => 'count', 'as' => 'procs'],
                                ['agg' => 'sum', 'field' => 'summ', 'as' => 'revenue'],
                            ],
                            'order_by' => [['field' => 'day_start', 'dir' => 'asc']],
                            'limit' => 400,
                        ],
                    ],
                    'derive' => [],
                    'sections' => [
                        [
                            'type' => 'metrics',
                            'title' => 'Headline',
                            'width' => 'full',
                            'items' => [
                                [
                                    'label' => 'Revenue',
                                    'from' => 'now',
                                    'field' => 'revenue',
                                    'format' => 'money',
                                    'compare' => ['from' => 'prev', 'field' => 'revenue'],
                                    'good' => 'up',
                                    'spark' => ['from' => 'daily', 'field' => 'revenue'],
                                    'link' => [
                                        'target' => 'procedures.list',
                                        'params' => [
                                            'date_from' => ['period' => 'start'],
                                            'date_to' => ['period' => 'end'],
                                            'enabled' => 1,
                                        ],
                                    ],
                                ],
                                [
                                    'label' => 'Procedures',
                                    'from' => 'now',
                                    'field' => 'procs',
                                    'format' => 'int',
                                    'compare' => ['from' => 'prev', 'field' => 'procs'],
                                    'good' => 'up',
                                ],
                            ],
                            'links' => [
                                [
                                    'target' => 'procedures.list',
                                    'label' => 'Open journal',
                                    'params' => [
                                        'date_from' => ['period' => 'start'],
                                        'date_to' => ['period' => 'end'],
                                        'enabled' => 1,
                                    ],
                                ],
                            ],
                        ],
                        [
                            'type' => 'chart',
                            'title' => 'Trend',
                            'width' => 'full',
                            'chart_type' => 'area',
                            'from' => 'daily',
                            'x' => 'day_start',
                            'series' => [
                                ['field' => 'revenue', 'label' => 'Revenue'],
                                ['field' => 'procs', 'label' => 'Procedures', 'y_axis' => 'right'],
                            ],
                            'options' => ['smooth' => true, 'height' => 'l', 'palette' => 'ocean'],
                        ],
                    ],
                ],
            ],
            [
                'name' => 'pivot_matrix',
                'recipe' => [
                    'v' => 1,
                    'id' => 'pivot_demo',
                    'title' => 'Pivot matrix',
                    'requires' => ['procedures'],
                    'queries' => [],
                    'derive' => [],
                    'sections' => [
                        [
                            'type' => 'pivot',
                            'title' => 'Matrix',
                            'grain' => 'month_to_date',
                            'metrics' => [
                                [
                                    'id' => 'procs',
                                    'label' => 'Procedures',
                                    'from' => 'procedures',
                                    'agg' => 'count',
                                    'where' => [
                                        ['field' => 'summ', 'op' => '>', 'value' => 0],
                                        ['field' => 'enabled', 'op' => '>', 'value' => 0],
                                    ],
                                ],
                                [
                                    'id' => 'guests',
                                    'label' => 'Guests',
                                    'from' => 'guests',
                                    'agg' => 'count',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * Default blank recipe for constructor (no foreign datasets assumed).
     *
     * @return array<string,mixed>
     */
    public static function blankRecipe(string $familyId = 'my_report', string $title = 'My report'): array
    {
        return [
            'v' => 1,
            'id' => $familyId,
            'title' => $title,
            'requires' => [],
            'queries' => [],
            'derive' => [],
            'sections' => [
                [
                    'type' => 'text',
                    'title' => 'Note',
                    'body' => 'Edit this recipe. See /bi/legend for datasets available on this instance.',
                ],
            ],
        ];
    }

    private static function columnExists(string $table, string $col): bool
    {
        if (!Database::tableExists($table)) {
            return false;
        }
        if (method_exists('Database', 'columnExists')) {
            return Database::columnExists($table, $col);
        }
        static $cache = [];
        $key = $table;
        if (!isset($cache[$key])) {
            $cache[$key] = [];
            foreach (Database::pdo()->query('SHOW COLUMNS FROM `' . str_replace('`', '``', $table) . '`')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cache[$key][(string)$c['Field']] = true;
            }
        }
        return isset($cache[$key][$col]);
    }
}
