<?php
declare(strict_types=1);

/**
 * One quick chart without a saved recipe (op `bi.chart.build`, used by the assistant).
 *
 * Numbers come either from a BI dataset (the same whitelist and query builder as recipes) or from `labels` +
 * `series` the caller already has: from another tool, from the web or from what the model knows (shown under the chart). The result is an ordinary `chart` section for ReportRenderer::chartHtml().
 */
final class BiChart
{
    public const BLOCK = 'bi.chart';
    private const TYPES = ['line', 'bar', 'area', 'pie', 'doughnut'];
    private const PERIODS = ['day', 'week', 'month', 'quarter', 'year'];
    private const MAX_POINTS = 400;
    private const MAX_SERIES = 12;

    /**
     * @param array<string,mixed> $in
     * @return array{section:array<string,mixed>,data:array<string,mixed>} data = compact numbers for the model
     */
    public static function build(array $in): array
    {
        $type = strtolower(trim((string)($in['chart_type'] ?? 'bar')));
        if (!in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException('chart_type: ' . implode('|', self::TYPES));
        }
        $dataset = trim((string)($in['dataset'] ?? ''));
        [$labels, $series, $data] = $dataset !== '' ? self::fromDataset($dataset, $in) : self::fromPoints($in);
        if ($labels === [] || $series === []) {
            return ['section' => [], 'data' => $data + ['empty' => true]];
        }
        if ($type === 'pie' || $type === 'doughnut') {
            // A pie shows parts of one whole.
            $series = array_slice($series, 0, 1);
        }
        // Not `format`: that one asks for the JSON answer.
        $format = in_array($in['units'] ?? '', ['money', 'int', 'dec1', 'pct'], true) ? (string)$in['units'] : '';
        $sets = [];
        $totals = [];
        foreach ($series as $s) {
            $sets[] = ['label' => $s['name'], 'data' => $s['values'], 'chart_type' => $type, 'y_axis' => 'left'] + ($format !== '' ? ['format' => $format] : []);
            $known = array_values(array_filter($s['values'], static fn ($v): bool => $v !== null));
            $totals[$s['name']] = ['sum' => round(array_sum($known), 2), 'min' => $known === [] ? null : min($known), 'max' => $known === [] ? null : max($known)];
        }
        $section = [
            'type' => 'chart',
            'title' => mb_substr(trim((string)($in['title'] ?? '')), 0, 160, 'UTF-8'),
            'chart_type' => $type,
            'labels' => $labels,
            'datasets' => $sets,
            'percent_axis' => ['left' => false, 'right' => false],
            'options' => [
                'height' => count($labels) > 14 && !empty($in['horizontal']) ? 'l' : 'm',
                'stacked' => !empty($in['stacked']),
                'horizontal' => $type === 'bar' && !empty($in['horizontal']),
                'top_down' => true,
            ],
        ];
        if ($dataset === '') {
            // Numbers the caller brought: say where they are from, unless a tool of this system gave them.
            $source = in_array($in['source'] ?? '', ['tool', 'web'], true) ? (string)$in['source'] : 'knowledge';
            $url = trim((string)($in['source_url'] ?? ''));
            if ($source !== 'tool') {
                $section['source'] = ['kind' => $source, 'url' => preg_match('~^https?://[^\s]+$~i', $url) ? mb_substr($url, 0, 1000, 'UTF-8') : ''];
            }
            $data['source'] = $source;
        }
        if (in_array($in['x'] ?? '', self::PERIODS, true)) {
            // Time runs from left to right.
            $section['options']['horizontal'] = false;
            $section['options']['height'] = 'm';
            // One measure over time is one colour; categories keep their own.
            $section['options']['color_by'] = 'series';
        }
        $rows = [];
        foreach (array_slice($labels, 0, 60) as $i => $l) {
            $rows[] = array_merge([$l], array_map(static fn (array $s) => $s['values'][$i], $series));
        }

        return ['section' => $section, 'data' => $data + ['columns' => array_merge(['x'], array_column($series, 'name')), 'rows' => $rows, 'totals' => $totals]];
    }

    /** Datasets a quick chart can use, in one line each. */
    public static function guide(): string
    {
        $out = [];
        foreach (BiDatasetCatalog::datasets() as $ds) {
            if (empty($ds['available']) || BiDatasetCatalog::closed($ds) || !isset($ds['period_field'])) {
                continue;
            }
            $out[] = '- ' . self::describe($ds);
        }

        return implode("\n", $out);
    }

    /** @param array<string,mixed> $ds */
    private static function describe(array $ds): string
    {
        $fields = [];
        foreach ($ds['fields'] as $f) {
            $id = (string)$f['id'];
            $values = [];
            foreach ((array)($f['values'] ?? []) as $k => $v) {
                $values[] = $k . '=' . t((string)$v);
            }
            $fields[] = $id . ($values !== [] ? '(' . implode(',', $values) . ')' : '');
        }
        foreach ($ds['joins'] as $j) {
            $other = BiDatasetCatalog::get((string)$j['dataset']);
            if ($other !== null && !empty($other['available']) && BiDatasetCatalog::resolveColumn($other, 'name') !== null) {
                $fields[] = $j['dataset'] . '.name';
            }
        }
        $note = trim((string)($ds['chart']['note'] ?? ''));

        return $ds['id'] . ' (' . $ds['label'] . '): ' . implode(', ', $fields) . ($note !== '' ? '. ' . $note : '');
    }

    /** @param array<string,mixed> $in @return array{0:list<string>,1:list<array{name:string,values:list<float|null>}>,2:array<string,mixed>} */
    private static function fromPoints(array $in): array
    {
        $labels = array_map([self::class, 'label'], array_slice(array_values((array)($in['labels'] ?? [])), 0, self::MAX_POINTS));
        $series = [];
        foreach (array_slice(array_values((array)($in['series'] ?? [])), 0, self::MAX_SERIES) as $i => $s) {
            $values = array_values((array)($s['values'] ?? []));
            if (count($values) !== count($labels)) {
                throw new InvalidArgumentException('series[' . $i . '].values must have ' . count($labels) . ' numbers, one per label; use null for a gap');
            }
            $series[] = [
                'name' => self::label($s['name'] ?? '') ?: (string)($i + 1),
                'values' => array_map(static fn ($v): ?float => is_numeric($v) ? (float)$v : null, $values),
            ];
        }
        if ($labels === [] || $series === []) {
            throw new InvalidArgumentException('Pass dataset + x, or labels + series[{name, values}]');
        }

        return [$labels, $series, []];
    }

    /** @param array<string,mixed> $in @return array{0:list<string>,1:list<array{name:string,values:list<float|null>}>,2:array<string,mixed>} */
    private static function fromDataset(string $id, array $in): array
    {
        $ds = BiDatasetCatalog::get($id);
        if ($ds === null || empty($ds['available'])) {
            throw new InvalidArgumentException('Unknown dataset. Available:' . "\n" . self::guide());
        }
        $periodField = (string)($ds['period_field'] ?? '');
        $x = trim((string)($in['x'] ?? ''));
        $period = in_array($x, self::PERIODS, true) ? $x : '';
        if ($x === '' || ($period !== '' && $periodField === '')) {
            throw new InvalidArgumentException('x: ' . implode('|', self::PERIODS) . ' or a field. ' . self::describe($ds));
        }
        // period_field holds a column, fields are addressed by id.
        $dateField = '';
        foreach ($ds['fields'] as $f) {
            if (($f['col'] ?? '') === $periodField) {
                $dateField = (string)$f['id'];
            }
        }
        $split = trim((string)($in['split'] ?? ''));
        $value = trim((string)($in['value'] ?? ''));
        $agg = strtolower(trim((string)($in['agg'] ?? ''))) ?: ($value === '' ? 'count' : 'sum');

        $where = array_values((array)($ds['chart']['where'] ?? []));
        $shown = [];
        foreach (array_values((array)($in['where'] ?? [])) as $w) {
            if (!is_array($w)) {
                continue;
            }
            $w = ['field' => (string)($w['field'] ?? ''), 'op' => (string)($w['op'] ?? '='), 'value' => $w['value'] ?? null];
            // The caller's condition replaces the default one on the same field.
            $where = array_values(array_filter($where, static fn (array $d): bool => $d['field'] !== $w['field']));
            $where[] = $w;
            $shown[] = $w;
        }
        foreach (['date_from' => '>=', 'date_to' => '<='] as $k => $op) {
            $d = trim((string)($in[$k] ?? ''));
            if ($d === '') {
                continue;
            }
            if ($dateField === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                throw new InvalidArgumentException($k . ': YYYY-MM-DD, only for datasets with a date');
            }
            $where[] = ['field' => $dateField, 'op' => $op, 'value' => self::isUnix($ds, $dateField) ? strtotime($d . ($op === '<=' ? ' 23:59:59' : ' 00:00:00')) : $d];
        }

        $select = [$period !== '' ? ['bucket' => $period, 'field' => $dateField, 'as' => 'x'] : ['field' => $x, 'as' => 'x']];
        $group = ['x'];
        if ($split !== '') {
            $select[] = ['field' => $split, 'as' => 's'];
            $group[] = 's';
        }
        $select[] = ['agg' => $agg, 'as' => 'v'] + ($value !== '' ? ['field' => $value] : []);
        $query = [
            'as' => 'q',
            'from' => $id,
            'period' => false,
            'join' => self::joins($ds, array_merge([$x, $split, $value], array_column($where, 'field'))),
            'where' => $where,
            'select' => $select,
            'group_by' => $group,
            'order_by' => [['field' => $period !== '' ? 'x' : 'v', 'dir' => $period !== '' ? 'asc' : 'desc']],
            'limit' => 5000,
        ];
        try {
            // runQuery() hides a broken query behind an empty result; the caller needs the reason.
            BiQueryBuilder::build($query, []);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException($e->getMessage() . '. ' . self::describe($ds));
        }
        $rows = BiRecipeEngine::runQuery($query, []);

        $names = self::valueLabels($ds, $split);
        $xNames = self::valueLabels($ds, $x);
        $cells = [];
        $order = [];
        $weight = [];
        foreach ($rows as $r) {
            $k = $period !== '' ? self::day($r['x']) : ($xNames[(string)$r['x']] ?? self::label($r['x']));
            $s = $split === '' ? '' : ($names[(string)$r['s']] ?? self::label($r['s']));
            $order[$k] = true;
            // Different rows can share a label (two types with one name).
            $cells[$s][$k] = isset($cells[$s][$k]) && in_array($agg, ['sum', 'count'], true) ? $cells[$s][$k] + (float)$r['v'] : (float)$r['v'];
            $weight[$s] = ($weight[$s] ?? 0) + abs((float)$r['v']);
        }
        $additive = in_array($agg, ['sum', 'count'], true);
        $keys = array_map('strval', array_keys($order));
        if ($period !== '' && $additive) {
            // The asked range, but not the future: months without rows are zeros, not missing points.
            foreach (['date_from', 'date_to'] as $k) {
                $d = trim((string)($in[$k] ?? ''));
                if ($d !== '' && $keys !== []) {
                    $keys[] = self::periodStart(min($d, date('Y-m-d')), $period);
                }
            }
            $keys = self::everyPeriod($keys, $period);
        }
        if (count($keys) > self::MAX_POINTS) {
            throw new InvalidArgumentException(count($keys) . ' points, the limit is ' . self::MAX_POINTS . '. Use a longer period step or a shorter date range');
        }
        arsort($weight);
        $limit = max(2, min(30, (int)($in['limit'] ?? 12)));
        $rest = t('bi.chart.other');
        if ($period === '' && count($keys) > $limit) {
            // A real category may have the same name as the rest: it joins the rest once.
            $tail = array_diff(array_slice($keys, $limit), [$rest]);
            $keys = array_slice($keys, 0, $limit);
            if ($additive) {
                foreach ($cells as $s => $c) {
                    $cells[$s][$rest] = ($c[$rest] ?? 0) + array_sum(array_intersect_key($c, array_flip($tail)));
                }
                $keys = array_values(array_diff($keys, [$rest]));
                $keys[] = $rest;
            }
        }
        $top = array_map('strval', array_keys($weight));
        $max = min(self::MAX_SERIES, $limit);
        if ($additive && count($top) > $max && in_array($rest, $top, true)) {
            $top = array_merge(array_values(array_diff($top, [$rest])), [$rest]);
        }
        $tail = array_slice($top, $max);
        $series = [];
        foreach (array_slice($top, 0, $max) as $s) {
            $series[] = [
                'name' => $s !== '' ? $s : ($value !== '' ? t('bi.chart.agg.' . $agg) : t('bi.chart.agg.count')),
                'values' => array_map(static fn (string $k): ?float => isset($cells[$s][$k]) ? round($cells[$s][$k], 2) : ($additive ? 0.0 : null), $keys),
            ];
        }
        if ($tail !== [] && $additive) {
            $series[] = ['name' => $rest, 'values' => array_map(static function (string $k) use ($tail, $cells): float {
                $sum = 0.0;
                foreach ($tail as $s) {
                    $sum += $cells[$s][$k] ?? 0;
                }

                return round($sum, 2);
            }, $keys)];
        }
        $labels = $period !== '' ? array_map(static fn (string $d): string => self::periodLabel($d, $period), $keys) : $keys;

        return [$labels, $series, array_filter([
            'dataset' => $id,
            'filters' => $shown,
            'default_filters' => (string)($ds['chart']['note'] ?? ''),
            'hidden_series' => $additive ? [] : $tail,
        ])];
    }

    /** @param array<string,mixed> $ds @param list<string> $fields @return list<array<string,string>> */
    private static function joins(array $ds, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $other = strpos($f, '.') !== false ? explode('.', $f, 2)[0] : '';
            foreach ($ds['joins'] as $j) {
                if ($other !== '' && $j['dataset'] === $other && !isset($out[$other])) {
                    $out[$other] = ['dataset' => $other, 'left' => (string)$j['left'], 'right' => (string)$j['right']];
                }
            }
        }

        return array_values($out);
    }

    /** @param array<string,mixed> $ds @return array<string,string> */
    private static function valueLabels(array $ds, string $field): array
    {
        $meta = $field !== '' && strpos($field, '.') === false ? BiDatasetCatalog::fieldMeta($ds, $field) : null;

        return array_map(static fn ($k): string => t((string)$k), (array)($meta['values'] ?? []));
    }

    /** @param array<string,mixed> $ds */
    private static function isUnix(array $ds, string $field): bool
    {
        $type = strtolower((string)(BiDatasetCatalog::fieldMeta($ds, $field)['type'] ?? 'datetime'));

        return $type !== 'date' && $type !== 'date_ymd';
    }

    /** @param mixed $v */
    private static function day($v): string
    {
        return is_int($v) || is_float($v) ? date('Y-m-d', (int)$v) : substr((string)$v, 0, 10);
    }

    private static function periodStart(string $day, string $period): string
    {
        $ts = (int)strtotime($day);
        switch ($period) {
            case 'week':
                return date('Y-m-d', (int)strtotime('-' . ((int)date('N', $ts) - 1) . ' days', $ts));
            case 'month':
                return date('Y-m-01', $ts);
            case 'quarter':
                return date('Y', $ts) . '-' . sprintf('%02d', intdiv((int)date('n', $ts) - 1, 3) * 3 + 1) . '-01';
            case 'year':
                return date('Y-01-01', $ts);
            default:
                return $day;
        }
    }

    /** @param list<string> $days @return list<string> */
    private static function everyPeriod(array $days, string $period): array
    {
        if ($days === []) {
            return [];
        }
        $step = $period === 'quarter' ? '+3 months' : '+1 ' . $period;
        $out = [];
        for ($d = min($days), $end = max($days); $d <= $end && count($out) <= self::MAX_POINTS; $d = date('Y-m-d', (int)strtotime($d . ' ' . $step))) {
            $out[] = $d;
        }

        return $out;
    }

    private static function periodLabel(string $day, string $period): string
    {
        $ts = (int)strtotime($day);
        if ($period === 'year') {
            return date('Y', $ts);
        }
        if ($period === 'quarter') {
            return 'Q' . (int)ceil((int)date('n', $ts) / 3) . ' ' . date('Y', $ts);
        }

        return date($period === 'month' ? 'm.Y' : 'd.m.y', $ts);
    }

    /** @param mixed $v */
    private static function label($v): string
    {
        $s = trim((string)preg_replace('/\s+/u', ' ', is_scalar($v) ? (string)$v : ''));

        return $s === '' ? '—' : mb_substr($s, 0, 80, 'UTF-8');
    }

    /**
     * `assistant.block.render`: a chart kept with an answer becomes markup again.
     *
     * @param mixed $payload
     * @return mixed
     */
    public static function onBlock($payload)
    {
        if (is_array($payload) && ($payload['block']['kind'] ?? '') === self::BLOCK && is_array($payload['block']['data'] ?? null)) {
            $sec = $payload['block']['data'];
            $title = trim((string)($sec['title'] ?? ''));
            $payload['html'] = ($title !== '' ? '<div class="bi-chart-title">' . e($title) . '</div>' : '') . ReportRenderer::chartHtml($sec) . self::sourceHtml((array)($sec['source'] ?? []));
            $payload['assets'] = 'bi';
        }

        return $payload;
    }

    /** @param array<string,string> $src */
    private static function sourceHtml(array $src): string
    {
        if ($src === []) {
            return '';
        }
        $url = (string)($src['url'] ?? '');

        return '<p class="muted bi-chart-source">' . te($src['kind'] === 'web' ? 'bi.chart.source.web' : 'bi.chart.source.knowledge')
            . ($url !== '' ? ' <a href="' . e($url) . '" target="_blank" rel="noopener noreferrer" data-nav-no-ret>' . e((string)parse_url($url, PHP_URL_HOST)) . '</a>' : '') . '</p>';
    }
}
