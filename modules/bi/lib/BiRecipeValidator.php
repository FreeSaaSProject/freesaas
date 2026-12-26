<?php
declare(strict_types=1);

/**
 * Validate KPI JSON recipes (schema + dry-run via engine).
 */
final class BiRecipeValidator
{
    /**
     * @param array<string,mixed>|string $recipe
     * @return array{ok:bool,errors:list<string>,warnings:list<string>,recipe?:array<string,mixed>,dry_run?:array<string,mixed>}
     */
    public static function validate($recipe, string $expectedId = '', bool $dryRun = true): array
    {
        $errors = [];
        $warnings = [];

        if (is_string($recipe)) {
            $recipe = trim($recipe);
            if ($recipe === '') {
                return ['ok' => false, 'errors' => ['empty_recipe'], 'warnings' => []];
            }
            $decoded = json_decode($recipe, true);
            if (!is_array($decoded)) {
                return ['ok' => false, 'errors' => ['json_invalid'], 'warnings' => []];
            }
            $recipe = $decoded;
        }
        if (!is_array($recipe)) {
            return ['ok' => false, 'errors' => ['recipe_not_object'], 'warnings' => []];
        }

        $v = (int)($recipe['v'] ?? 0);
        if ($v !== 1) {
            $errors[] = 'v: must be 1';
        }

        $id = BiFamilyDefsRepository::safeId((string)($recipe['id'] ?? ''));
        if ($id === '' || strlen($id) < 2) {
            $errors[] = 'id: invalid';
        }
        if ($expectedId !== '' && $id !== BiFamilyDefsRepository::safeId($expectedId)) {
            $errors[] = 'id_mismatch: recipe id "' . $id . '", expected "' . $expectedId . '"';
        }
        if (ReportRegistry::isBuiltinId($id)) {
            $warnings[] = 'id_shadows_builtin';
        }

        $title = trim((string)($recipe['title'] ?? ''));
        if ($title === '') {
            $warnings[] = 'title_empty';
        }

        $requires = is_array($recipe['requires'] ?? null) ? $recipe['requires'] : [];
        foreach ($requires as $i => $req) {
            $req = (string)$req;
            $ds = BiDatasetCatalog::get($req);
            if ($ds === null) {
                $errors[] = 'requires[' . $i . ']: unknown dataset ' . $req;
            } elseif (!BiDatasetCatalog::isReady($req)) {
                $warnings[] = 'requires_unavailable:' . $req;
            }
        }

        if (trim((string)($recipe['runner'] ?? '')) !== '') {
            $errors[] = 'runner: removed — use queries/derive instead';
        }

        self::validateControls($recipe['controls'] ?? null, $errors, $warnings);
        self::validatePrivacy($recipe, $errors);

        $frameNames = [];
        $queries = is_array($recipe['queries'] ?? null) ? $recipe['queries'] : [];
        if (count($queries) > BiRecipeEngine::MAX_QUERIES) {
            $errors[] = 'queries: too many (max ' . BiRecipeEngine::MAX_QUERIES . ')';
        }
        foreach ($queries as $i => $q) {
            if (!is_array($q)) {
                $errors[] = 'queries[' . $i . ']: not object';
                continue;
            }
            $as = (string)($q['as'] ?? '');
            if ($as === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $as)) {
                $errors[] = 'queries[' . $i . '].as: invalid';
            } else {
                $frameNames[$as] = true;
            }
            self::validateQuery($q, 'queries[' . $i . ']', $errors);
            self::validateWhen($q['when'] ?? null, 'queries[' . $i . '].when', $errors);
        }

        $derive = is_array($recipe['derive'] ?? null) ? $recipe['derive'] : [];
        if (count($derive) > BiRecipeEngine::MAX_DERIVE_STEPS) {
            $errors[] = 'derive: too many steps (max ' . BiRecipeEngine::MAX_DERIVE_STEPS . ')';
        }
        foreach ($derive as $i => $d) {
            if (!is_array($d)) {
                $errors[] = 'derive[' . $i . ']: not object';
                continue;
            }
            $as = (string)($d['as'] ?? '');
            $from = (string)($d['from'] ?? '');
            if ($as === '' || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $as)) {
                $errors[] = 'derive[' . $i . '].as: invalid';
            }
            if ($from === '' || !isset($frameNames[$from])) {
                $okFrom = isset($frameNames[$from]);
                if (!$okFrom) {
                    for ($j = 0; $j < $i; $j++) {
                        if (is_array($derive[$j] ?? null) && (string)($derive[$j]['as'] ?? '') === $from) {
                            $okFrom = true;
                            break;
                        }
                    }
                }
                if (!$okFrom) {
                    $errors[] = 'derive[' . $i . '].from: unknown frame ' . $from;
                }
            }
            if ($as !== '') {
                $frameNames[$as] = true;
            }
            $joinFrame = $d['join_frame'] ?? null;
            if (is_array($joinFrame)) {
                $jf = (string)($joinFrame['frame'] ?? '');
                if ($jf === '' || !isset($frameNames[$jf])) {
                    $errors[] = 'derive[' . $i . '].join_frame.frame: unknown';
                }
                $jt = strtolower((string)($joinFrame['type'] ?? 'left'));
                if (!in_array($jt, ['left', 'inner', 'cross'], true)) {
                    $errors[] = 'derive[' . $i . '].join_frame.type: bad';
                }
                if ($jt === 'cross') {
                    $warnings[] = 'derive[' . $i . '].join_frame: cross join bounded to '
                        . BiRecipeEngine::MAX_CROSS_CELLS . ' cells at runtime';
                }
                if (isset($joinFrame['range']) && !is_array($joinFrame['range'])) {
                    $errors[] = 'derive[' . $i . '].join_frame.range: need object';
                }
            }
            $expandKey = BiDeriveRegistry::expandKeyIn(is_array($d) ? $d : []);
            if ($expandKey !== null) {
                if (!BiDeriveRegistry::has($expandKey)) {
                    $errors[] = 'derive[' . $i . '].' . $expandKey . ': step not registered (enable owning module)';
                } else {
                    $ex = $d[$expandKey] ?? null;
                    if ($expandKey === 'expand_shift_lanes' && is_array($ex)) {
                        $mode = strtolower((string)($ex['mode'] ?? 'tickets'));
                        if (!in_array($mode, ['tickets', 'cash', ''], true)) {
                            $errors[] = 'derive[' . $i . '].expand_shift_lanes.mode: tickets|cash';
                        }
                    } elseif ($ex !== true && !is_array($ex)) {
                        $errors[] = 'derive[' . $i . '].' . $expandKey . ': bool|object';
                    }
                }
            }
            self::validateWhen($d['when'] ?? null, 'derive[' . $i . '].when', $errors);
            if (isset($d['filter'])) {
                BiExpr::validate($d['filter'], 'derive[' . $i . '].filter', $errors);
            }
            if (isset($d['having'])) {
                BiExpr::validate($d['having'], 'derive[' . $i . '].having', $errors);
            }
            foreach (['compute', 'compute_after'] as $ck) {
                $compute = is_array($d[$ck] ?? null) ? $d[$ck] : [];
                foreach ($compute as $ci => $c) {
                    if (!is_array($c) || !isset($c['expr'])) {
                        $errors[] = 'derive[' . $i . '].' . $ck . '[' . $ci . ']: need expr';
                        continue;
                    }
                    BiExpr::validate($c['expr'], 'derive[' . $i . '].' . $ck . '[' . $ci . '].expr', $errors);
                }
            }
            if (array_key_exists('group_by', $d) && !is_array($d['group_by'])) {
                $errors[] = 'derive[' . $i . '].group_by: need array';
            }
            $aggs = is_array($d['aggs'] ?? null) ? $d['aggs'] : [];
            $allowedAggs = [
                'count', 'count_where', 'count_distinct', 'sum', 'avg', 'min', 'max',
                'first', 'join', 'join_where', 'collect',
            ];
            foreach ($aggs as $ai => $agg) {
                if (!is_array($agg)) {
                    $errors[] = 'derive[' . $i . '].aggs[' . $ai . ']: not object';
                    continue;
                }
                $op = strtolower((string)($agg['op'] ?? ''));
                if (!in_array($op, $allowedAggs, true)) {
                    $errors[] = 'derive[' . $i . '].aggs[' . $ai . '].op: bad';
                }
                if (isset($agg['where'])) {
                    BiExpr::validate($agg['where'], 'derive[' . $i . '].aggs[' . $ai . '].where', $errors);
                }
            }
            $windows = is_array($d['window'] ?? null) ? $d['window'] : [];
            foreach ($windows as $wi => $w) {
                if (!is_array($w)) {
                    $errors[] = 'derive[' . $i . '].window[' . $wi . ']: not object';
                    continue;
                }
                $fn = strtolower((string)($w['fn'] ?? ''));
                if (!in_array($fn, ['rank', 'row_number', 'dense_rank'], true)) {
                    $errors[] = 'derive[' . $i . '].window[' . $wi . '].fn: bad';
                }
            }
        }

        $sections = is_array($recipe['sections'] ?? null) ? $recipe['sections'] : [];
        if ($sections === []) {
            $errors[] = 'sections: empty';
        }
        foreach ($sections as $i => $sec) {
            if (!is_array($sec)) {
                $errors[] = 'sections[' . $i . ']: not object';
                continue;
            }
            self::validateWhen($sec['when'] ?? null, 'sections[' . $i . '].when', $errors);
            $type = (string)($sec['type'] ?? '');
            if (!in_array($type, ['metrics', 'table', 'pivot', 'text', 'chart'], true)) {
                $errors[] = 'sections[' . $i . '].type: bad';
                continue;
            }
            $width = strtolower(trim((string)($sec['width'] ?? 'full')));
            if ($width !== '' && !in_array($width, ['full', 'half', 'third'], true)) {
                $errors[] = 'sections[' . $i . '].width: bad';
            }
            if (class_exists('BiLinkTargets', false)) {
                if (isset($sec['link'])) {
                    BiLinkTargets::validateSpec($sec['link'], 'sections[' . $i . '].link', $errors, $type === 'chart' || $type === 'table');
                }
                if (isset($sec['links']) && is_array($sec['links'])) {
                    foreach ($sec['links'] as $li => $ls) {
                        BiLinkTargets::validateSpec($ls, 'sections[' . $i . '].links[' . $li . ']', $errors, false);
                    }
                }
            }
            $needsFrom = $type === 'table' || $type === 'chart';
            if ($type === 'chart') {
                $chartTypeEarly = strtolower(trim((string)($sec['chart_type'] ?? 'line')));
                if ($chartTypeEarly === 'gauge') {
                    $needsFrom = false;
                }
            }
            if ($needsFrom) {
                $from = (string)($sec['from'] ?? '');
                if ($from === '' || !isset($frameNames[$from])) {
                    $errors[] = 'sections[' . $i . '].from: unknown frame';
                }
            }
            if ($type === 'table') {
                $columns = is_array($sec['columns'] ?? null) ? $sec['columns'] : [];
                foreach ($columns as $ci => $col) {
                    if (!is_array($col)) {
                        continue;
                    }
                    $fmt = strtolower((string)($col['format'] ?? ''));
                    if ($fmt !== '' && !in_array($fmt, ['user_badge', 'int', 'money', 'dec1', 'pct'], true)) {
                        $errors[] = 'sections[' . $i . '].columns[' . $ci . '].format: bad';
                    }
                    self::validatePctOf($col['pct_of'] ?? null, 'sections[' . $i . '].columns[' . $ci . '].pct_of', $frameNames, $errors, false);
                    if (isset($col['link']) && is_array($col['link']) && class_exists('BiLinkTargets', false)) {
                        BiLinkTargets::validateSpec($col['link'], 'sections[' . $i . '].columns[' . $ci . '].link', $errors, true);
                    }
                }
            }
            if ($type === 'chart') {
                $chartTypes = class_exists('BiRecipeEngine', false)
                    ? BiRecipeEngine::chartTypes()
                    : ['line', 'bar', 'doughnut', 'area', 'pie', 'funnel', 'radar', 'gauge', 'heatmap', 'treemap', 'sankey'];
                $chartType = strtolower(trim((string)($sec['chart_type'] ?? 'line')));
                if (!in_array($chartType, $chartTypes, true)) {
                    $errors[] = 'sections[' . $i . '].chart_type: bad';
                }
                $seriesTypes = ['line', 'bar', 'doughnut', 'area', 'pie', 'funnel', 'radar'];
                if ($chartType === 'gauge') {
                    $val = $sec['value'] ?? null;
                    if (!is_array($val) || trim((string)($val['from'] ?? '')) === '' || trim((string)($val['field'] ?? '')) === '') {
                        // allow shorthand from+field on section
                        if (trim((string)($sec['from'] ?? '')) === '' || trim((string)($sec['field'] ?? '')) === '') {
                            $errors[] = 'sections[' . $i . '].value: from+field required for gauge';
                        }
                    } elseif (!isset($frameNames[(string)$val['from']])) {
                        $errors[] = 'sections[' . $i . '].value.from: unknown frame';
                    }
                } elseif ($chartType === 'heatmap') {
                    foreach (['x', 'y'] as $req) {
                        if (trim((string)($sec[$req] ?? '')) === '') {
                            $errors[] = 'sections[' . $i . '].' . $req . ': required';
                        }
                    }
                } elseif ($chartType === 'sankey') {
                    foreach (['source', 'target'] as $req) {
                        if (trim((string)($sec[$req] ?? '')) === '') {
                            $errors[] = 'sections[' . $i . '].' . $req . ': required';
                        }
                    }
                } elseif ($chartType === 'treemap') {
                    if (trim((string)($sec['x'] ?? '')) === '') {
                        $errors[] = 'sections[' . $i . '].x: required';
                    }
                } else {
                    $x = trim((string)($sec['x'] ?? ''));
                    if ($x === '') {
                        $errors[] = 'sections[' . $i . '].x: required';
                    }
                    $series = is_array($sec['series'] ?? null) ? $sec['series'] : [];
                    if ($series === []) {
                        $errors[] = 'sections[' . $i . '].series: empty';
                    }
                    foreach ($series as $si => $ser) {
                        if (!is_array($ser)) {
                            $errors[] = 'sections[' . $i . '].series[' . $si . ']: not object';
                            continue;
                        }
                        if (trim((string)($ser['field'] ?? '')) === '') {
                            $errors[] = 'sections[' . $i . '].series[' . $si . '].field: required';
                        }
                        $st = strtolower(trim((string)($ser['chart_type'] ?? '')));
                        if ($st !== '' && !in_array($st, $seriesTypes, true)) {
                            $errors[] = 'sections[' . $i . '].series[' . $si . '].chart_type: bad';
                        }
                        $ya = strtolower(trim((string)($ser['y_axis'] ?? 'left')));
                        if (!in_array($ya, ['left', 'right'], true)) {
                            $errors[] = 'sections[' . $i . '].series[' . $si . '].y_axis: bad';
                        }
                        $sfmt = strtolower(trim((string)($ser['format'] ?? '')));
                        if ($sfmt !== '' && !in_array($sfmt, ['int', 'money', 'dec1', 'pct'], true)) {
                            $errors[] = 'sections[' . $i . '].series[' . $si . '].format: bad';
                        }
                        self::validatePctOf($ser['pct_of'] ?? null, 'sections[' . $i . '].series[' . $si . '].pct_of', $frameNames, $errors, false);
                    }
                }
                if (isset($sec['options']) && !is_array($sec['options'])) {
                    $errors[] = 'sections[' . $i . '].options: must be object';
                } elseif (isset($sec['options']) && is_array($sec['options'])) {
                    $cb = strtolower(trim((string)($sec['options']['color_by'] ?? '')));
                    if ($cb !== '' && !in_array($cb, ['category', 'series', 'field'], true)) {
                        $errors[] = 'sections[' . $i . '].options.color_by: bad';
                    }
                    $cf = trim((string)($sec['options']['color_field'] ?? ''));
                    if ($cf !== '' && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $cf) !== 1) {
                        $errors[] = 'sections[' . $i . '].options.color_field: bad';
                    }
                    if ($cb === 'field' && $cf === '') {
                        $errors[] = 'sections[' . $i . '].options.color_field: required when color_by=field';
                    }
                }
            }
            if ($type === 'metrics') {
                $items = is_array($sec['items'] ?? null) ? $sec['items'] : [];
                foreach ($items as $ii => $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $from = (string)($item['from'] ?? '');
                    if ($from === '' || !isset($frameNames[$from])) {
                        $errors[] = 'sections[' . $i . '].items[' . $ii . '].from: unknown';
                    }
                    self::validatePctOf($item['pct_of'] ?? null, 'sections[' . $i . '].items[' . $ii . '].pct_of', $frameNames, $errors, true);
                    $fmt = strtolower(trim((string)($item['format'] ?? '')));
                    if ($fmt !== '' && !in_array($fmt, ['int', 'money', 'dec1', 'pct'], true)) {
                        $errors[] = 'sections[' . $i . '].items[' . $ii . '].format: bad';
                    }
                    $good = strtolower(trim((string)($item['good'] ?? '')));
                    if ($good !== '' && $good !== 'up' && $good !== 'down') {
                        $errors[] = 'sections[' . $i . '].items[' . $ii . '].good: bad';
                    }
                    if (isset($item['compare']) && is_array($item['compare'])) {
                        $cf = (string)($item['compare']['from'] ?? '');
                        if ($cf === '' || !isset($frameNames[$cf])) {
                            $errors[] = 'sections[' . $i . '].items[' . $ii . '].compare.from: unknown';
                        }
                    }
                    if (isset($item['spark']) && is_array($item['spark'])) {
                        $sf = (string)($item['spark']['from'] ?? '');
                        if ($sf === '' || !isset($frameNames[$sf])) {
                            $errors[] = 'sections[' . $i . '].items[' . $ii . '].spark.from: unknown';
                        }
                    }
                    if (isset($item['link']) && class_exists('BiLinkTargets', false)) {
                        BiLinkTargets::validateSpec($item['link'], 'sections[' . $i . '].items[' . $ii . '].link', $errors, false);
                    }
                }
            }
            if ($type === 'pivot') {
                $grain = (string)($sec['grain'] ?? 'month_to_date');
                if (!in_array($grain, ['month_to_date', 'days_in_month'], true)) {
                    $errors[] = 'sections[' . $i . '].grain: bad';
                }
                $metrics = is_array($sec['metrics'] ?? null) ? $sec['metrics'] : [];
                if ($metrics === []) {
                    $errors[] = 'sections[' . $i . '].metrics: empty';
                }
                foreach ($metrics as $mi => $m) {
                    $from = (string)($m['from'] ?? '');
                    if (BiDatasetCatalog::get($from) === null) {
                        $errors[] = 'sections[' . $i . '].metrics[' . $mi . '].from: unknown dataset';
                    }
                }
            }
            if ($type === 'text') {
                $cleaned = BiText::sanitizeBody($sec['body'] ?? null, 'sections[' . $i . '].body', $errors);
                if ($cleaned !== null) {
                    $recipe['sections'][$i]['body'] = $cleaned;
                }
            }
            if ($type === 'html') {
                $errors[] = 'sections[' . $i . ']: html sections forbidden — use type=text';
            }
        }

        $dry = null;
        if ($dryRun && $errors === []) {
            ReportProgress::beginCollect();
            try {
                foreach ($requires as $req) {
                    if (!BiDatasetCatalog::isReady((string)$req)) {
                        $warnings[] = 'dry_run_skipped_unavailable:' . $req;
                    }
                }
                $params = ReportParams::normalize([
                    'year' => (int)date('Y'),
                    'month' => (int)date('n'),
                ]);
                $result = BiRecipeEngine::run($recipe, $params);
                if (!is_array($result['sections'] ?? null)) {
                    $errors[] = 'dry_run_missing_sections';
                } else {
                    $dry = [
                        'sections' => count($result['sections']),
                        'title' => (string)($result['title'] ?? ''),
                        'stages' => count(ReportProgress::collectStages()),
                    ];
                }
            } catch (Throwable $e) {
                $errors[] = 'dry_run: ' . $e->getMessage();
            }
            ReportProgress::reset();
        }

        $recipe['id'] = $id;
        if ($title !== '') {
            $recipe['title'] = $title;
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'recipe' => $recipe,
            'dry_run' => $dry,
        ];
    }

    /**
     * @param array<string,mixed> $q
     * @param list<string> $errors
     */
    private static function validateQuery(array $q, string $path, array &$errors): void
    {
        if (array_key_exists('period', $q) && !is_bool($q['period']) && !is_int($q['period'])) {
            if (is_string($q['period'])) {
                $pm = strtolower(trim($q['period']));
                if (!in_array($pm, ['prev', 'prev_year', 'false', '0', 'off', 'true', '1', 'on', ''], true)) {
                    $errors[] = $path . '.period: bad (true|false|prev|prev_year)';
                }
            } else {
                $errors[] = $path . '.period: bad';
            }
        }
        $from = (string)($q['from'] ?? '');
        if (BiDatasetCatalog::get($from) === null) {
            $errors[] = $path . '.from: unknown dataset ' . $from;
            return;
        }
        $joins = is_array($q['join'] ?? null) ? $q['join'] : [];
        foreach ($joins as $ji => $j) {
            if (!is_array($j)) {
                $errors[] = $path . '.join[' . $ji . ']: not object';
                continue;
            }
            $to = (string)($j['dataset'] ?? '');
            $left = (string)($j['left'] ?? '');
            $right = (string)($j['right'] ?? '');
            if (BiDatasetCatalog::findJoin($from, $to, $left, $right) === null) {
                $errors[] = $path . '.join[' . $ji . ']: not allowed';
            }
        }
        $select = is_array($q['select'] ?? null) ? $q['select'] : [];
        if ($select === []) {
            $errors[] = $path . '.select: empty';
        }
        foreach ($select as $si => $sel) {
            if (!is_array($sel)) {
                $errors[] = $path . '.select[' . $si . ']: not object';
                continue;
            }
            if (isset($sel['agg'])) {
                $agg = strtolower((string)$sel['agg']);
                if (!in_array($agg, ['count', 'sum', 'avg', 'min', 'max', 'count_distinct'], true)) {
                    $errors[] = $path . '.select[' . $si . '].agg: bad';
                }
                if (!empty($sel['field'])) {
                    self::validateFieldRef((string)$sel['field'], $from, $joins, $path . '.select[' . $si . '].field', $errors);
                }
            } elseif (isset($sel['bucket'])) {
                $bucket = strtolower((string)$sel['bucket']);
                if (!in_array($bucket, BiQueryBuilder::BUCKETS, true)) {
                    $errors[] = $path . '.select[' . $si . '].bucket: bad';
                }
                if (!isset($sel['field'])) {
                    $errors[] = $path . '.select[' . $si . ']: bucket needs field';
                } else {
                    self::validateFieldRef((string)$sel['field'], $from, $joins, $path . '.select[' . $si . '].field', $errors);
                }
            } elseif (!isset($sel['field'])) {
                $errors[] = $path . '.select[' . $si . ']: need field, agg, or bucket';
            } else {
                self::validateFieldRef((string)$sel['field'], $from, $joins, $path . '.select[' . $si . '].field', $errors);
            }
        }
        $where = is_array($q['where'] ?? null) ? $q['where'] : [];
        foreach ($where as $wi => $w) {
            if (!is_array($w) || !isset($w['field'], $w['op'])) {
                $errors[] = $path . '.where[' . $wi . ']: need field+op';
                continue;
            }
            $op = (string)$w['op'];
            if (!in_array($op, ['=', '!=', '>', '>=', '<', '<=', 'in', 'not_in'], true)) {
                $errors[] = $path . '.where[' . $wi . '].op: bad';
            }
            self::validateFieldRef((string)$w['field'], $from, $joins, $path . '.where[' . $wi . '].field', $errors);
            if (!in_array($op, ['in', 'not_in'], true) && is_array($w['value'] ?? null)) {
                // Only {"period":"start"|"end"} markers are legal as an array value of a single-value comparison.
                self::validateHavingValue($w['value'], $path . '.where[' . $wi . '].value', $errors);
            }
        }
        $having = is_array($q['having'] ?? null) ? $q['having'] : [];
        foreach ($having as $hi => $h) {
            if (!is_array($h) || !isset($h['field'], $h['op'])) {
                $errors[] = $path . '.having[' . $hi . ']: need field+op';
                continue;
            }
            $op = (string)$h['op'];
            if (!in_array($op, ['=', '!=', '>', '>=', '<', '<=', 'in', 'not_in'], true)) {
                $errors[] = $path . '.having[' . $hi . '].op: bad';
            }
            // having.field may be a select alias (e.g. first_dt from agg min)
            self::validateHavingValue($h['value'] ?? null, $path . '.having[' . $hi . '].value', $errors);
        }
    }

    /**
     * @param mixed $controls
     * @param list<string> $errors
     * @param list<string> $warnings
     */
    /**
     * Optional `privacy: {k_min, subject, k_field}` — small-group suppression, enforced by the engine at run time.
     *
     * @param array<string,mixed> $recipe
     * @param list<string> $errors
     */
    private static function validatePrivacy(array $recipe, array &$errors): void
    {
        $p = $recipe['privacy'] ?? null;
        if ($p === null) {
            return;
        }
        if (!is_array($p)) {
            $errors[] = 'privacy: need object';
            return;
        }
        $k = $p['k_min'] ?? null;
        if (!is_int($k) || $k < 2 || $k > 1000) {
            $errors[] = 'privacy.k_min: integer 2..1000';
        }
        foreach (['subject', 'k_field'] as $key) {
            if (!is_string($p[$key] ?? null) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', (string)$p[$key])) {
                $errors[] = 'privacy.' . $key . ': column name required';
            }
        }
        foreach ((array)($recipe['sections'] ?? []) as $i => $sec) {
            if (is_array($sec) && (string)($sec['type'] ?? '') === 'pivot') {
                $errors[] = 'sections[' . $i . ']: pivot reads the dataset directly and cannot be used with privacy';
            }
        }
    }

    private static function validateControls($controls, array &$errors, array &$warnings): void
    {
        if ($controls === null) {
            return;
        }
        if (!is_array($controls)) {
            $errors[] = 'controls: need array';
            return;
        }
        if (count($controls) > 40) {
            $errors[] = 'controls: too many (max 40)';
            return;
        }
        $seenParams = [];
        foreach ($controls as $i => $c) {
            $path = 'controls[' . $i . ']';
            if (!is_array($c)) {
                $errors[] = $path . ': not object';
                continue;
            }
            $type = strtolower(trim((string)($c['type'] ?? '')));
            if (!in_array($type, ['period', 'select', 'checkbox'], true)) {
                $errors[] = $path . '.type: period|select|checkbox';
                continue;
            }
            if ($type === 'period') {
                continue;
            }
            $param = strtolower(trim((string)($c['param'] ?? '')));
            if ($param === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $param)) {
                $errors[] = $path . '.param: invalid';
                continue;
            }
            if (isset($seenParams[$param])) {
                $errors[] = $path . '.param: duplicate ' . $param;
            }
            $seenParams[$param] = true;
            if ($type === 'select') {
                $options = trim((string)($c['options'] ?? ''));
                if ($options === '' || !preg_match('/^[a-z][a-z0-9_.]*$/', $options)) {
                    $warnings[] = $path . '.options: missing or odd source';
                }
                $filter = trim((string)($c['filter'] ?? ''));
                if ($filter !== '' && !preg_match('/^[a-z][a-z0-9_]*$/', $filter)) {
                    $errors[] = $path . '.filter: invalid';
                }
            }
        }
    }

    /**
     * @param mixed $when
     * @param list<string> $errors
     */
    private static function validateWhen($when, string $path, array &$errors): void
    {
        if ($when === null) {
            return;
        }
        if (!is_array($when)) {
            $errors[] = $path . ': need object';
            return;
        }
        if (isset($when['grain'])) {
            $g = strtolower(trim((string)$when['grain']));
            if (!in_array($g, ['month', 'year'], true)) {
                $errors[] = $path . '.grain: month|year';
            }
        }
    }

    /**
     * @param mixed $value
     * @param list<string> $errors
     */
    private static function validateHavingValue($value, string $path, array &$errors): void
    {
        if (!is_array($value) || !isset($value['period'])) {
            return;
        }
        $which = strtolower(trim((string)$value['period']));
        if ($which !== 'start' && $which !== 'end') {
            $errors[] = $path . '.period: start|end';
        }
    }

    /**
     * pct_of: "field" or {field} or {from, field} (metrics may reference another frame).
     *
     * @param mixed $spec
     * @param array<string,bool> $frameNames
     * @param list<string> $errors
     */
    private static function validatePctOf($spec, string $path, array $frameNames, array &$errors, bool $allowFrom): void
    {
        if ($spec === null) {
            return;
        }
        if (is_string($spec)) {
            if (trim($spec) === '') {
                $errors[] = $path . ': empty field';
            }
            return;
        }
        if (!is_array($spec)) {
            $errors[] = $path . ': string|{field}|{from,field}';
            return;
        }
        if (trim((string)($spec['field'] ?? '')) === '') {
            $errors[] = $path . '.field: required';
        }
        if ($allowFrom && isset($spec['from'])) {
            $from = (string)$spec['from'];
            if ($from !== '' && !isset($frameNames[$from])) {
                $errors[] = $path . '.from: unknown frame';
            }
        } elseif (!$allowFrom && isset($spec['from'])) {
            // chart/table pct_of is same-row field only
            $errors[] = $path . ': use field name string (same row)';
        }
    }

    /**
     * @param list<array<string,mixed>> $joins
     * @param list<string> $errors
     */
    private static function validateFieldRef(string $field, string $from, array $joins, string $path, array &$errors): void
    {
        $field = trim($field);
        if ($field === '') {
            $errors[] = $path . ': empty';
            return;
        }
        if (strpos($field, '.') !== false) {
            [$dsId, $fid] = explode('.', $field, 2);
            $joined = false;
            foreach ($joins as $j) {
                if ((string)($j['dataset'] ?? '') === $dsId) {
                    $joined = true;
                    break;
                }
            }
            if (!$joined) {
                $errors[] = $path . ': dataset not joined ' . $dsId;
                return;
            }
            $ds = BiDatasetCatalog::get($dsId);
            if ($ds === null || BiDatasetCatalog::fieldMeta($ds, $fid) === null) {
                $errors[] = $path . ': unknown ' . $field;
            }
            return;
        }
        $ds = BiDatasetCatalog::get($from);
        if ($ds === null || BiDatasetCatalog::fieldMeta($ds, $field) === null) {
            $errors[] = $path . ': unknown ' . $field;
        }
    }
}
