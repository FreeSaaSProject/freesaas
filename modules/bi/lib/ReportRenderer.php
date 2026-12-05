<?php
declare(strict_types=1);

/**
 * HTML helpers for KPI report result sections.
 */
final class ReportRenderer
{
    /**
     * @param array<string,mixed> $report
     */
    public static function sectionsHtml(array $report): string
    {
        $sections = is_array($report['sections'] ?? null) ? $report['sections'] : [];
        $html = '<div class="bi-sections">';
        foreach ($sections as $sec) {
            if (!is_array($sec)) {
                continue;
            }
            $title = (string)($sec['title'] ?? '');
            $type = (string)($sec['type'] ?? 'table');
            $width = strtolower(trim((string)($sec['width'] ?? 'full')));
            if (!in_array($width, ['full', 'half', 'third'], true)) {
                $width = 'full';
            }
            $html .= '<section class="bi-section bi-w-' . e($width) . '" data-bi-reveal>';
            $html .= '<div class="bi-section-head">';
            if ($title !== '') {
                $html .= '<h2 class="bi-section-title">' . e($title) . '</h2>';
            }
            $html .= self::linksHtml(is_array($sec['links'] ?? null) ? $sec['links'] : []);
            $html .= '</div>';
            if ($type === 'metrics' && (is_array($sec['metric_items'] ?? null) || is_array($sec['metrics'] ?? null))) {
                $html .= self::metricsHtml($sec);
            } elseif ($type === 'chart') {
                $html .= self::chartHtml($sec);
            } elseif ($type === 'text') {
                $body = (string)($sec['body'] ?? '');
                if ($body !== '') {
                    $html .= '<div class="bi-text">' . e_nl($body) . '</div>';
                }
            } elseif ($type === 'html') {
                $html .= '<div class="bi-html">' . e_nl((string)($sec['html'] ?? '')) . '</div>';
            } else {
                $html .= self::tableHtml(
                    is_array($sec['columns'] ?? null) ? $sec['columns'] : [],
                    is_array($sec['rows'] ?? null) ? $sec['rows'] : [],
                    is_array($sec['col_max'] ?? null) ? $sec['col_max'] : [],
                    is_array($sec['col_min'] ?? null) ? $sec['col_min'] : []
                );
            }
            $html .= '</section>';
        }
        $html .= '</div>';
        return $html;
    }

    /**
     * @param array<string,mixed> $sec
     */
    private static function metricsHtml(array $sec): string
    {
        $html = '<dl class="bi-metrics">';
        $items = is_array($sec['metric_items'] ?? null) ? $sec['metric_items'] : [];
        if ($items !== []) {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $label = (string)($item['label'] ?? '');
                $tone = strtolower((string)($item['tone'] ?? ''));
                $good = strtolower((string)($item['good'] ?? 'up'));
                $delta = isset($item['delta_pct']) ? (float)$item['delta_pct'] : null;
                $toneClass = '';
                if ($tone !== '' && in_array($tone, ['good', 'warn', 'bad', 'neutral'], true)) {
                    $toneClass = ' bi-metric-' . $tone;
                } elseif ($delta !== null) {
                    $up = $delta >= 0;
                    $isGood = ($good === 'down') ? !$up : $up;
                    $toneClass = $isGood ? ' bi-metric-good' : ' bi-metric-bad';
                }
                $html .= '<div class="bi-metric' . $toneClass . '">';
                $html .= '<dt>' . e($label) . '</dt><dd>';
                $link = is_array($item['link'] ?? null) ? $item['link'] : null;
                $valueHtml = self::formatValue($item['value'] ?? '', (string)($item['format'] ?? ''));
                if ($link !== null && !empty($link['href'])) {
                    $html .= self::outboundA((string)$link['href'], $valueHtml, (string)($link['label'] ?? $label), false);
                } else {
                    $html .= $valueHtml;
                }
                $html .= self::pctSuffixHtml(isset($item['pct']) ? (float)$item['pct'] : null);
                if ($delta !== null) {
                    $arrow = $delta >= 0 ? '▲' : '▼';
                    $html .= ' <span class="bi-metric-delta" data-bi-delta="' . e((string)$delta) . '">'
                        . e($arrow . ' ' . BiRecipeEngine::formatPct(abs($delta))) . '</span>';
                }
                if (is_array($item['spark'] ?? null) && $item['spark'] !== []) {
                    $sparkJson = json_encode(array_values($item['spark']), JSON_UNESCAPED_UNICODE);
                    if ($sparkJson !== false) {
                        $html .= '<span class="bi-spark" data-bi-spark="' . e($sparkJson) . '" aria-hidden="true"></span>';
                    }
                }
                $html .= '</dd></div>';
            }
        } else {
            foreach ($sec['metrics'] as $k => $v) {
                $html .= '<div class="bi-metric"><dt>' . e((string)$k) . '</dt><dd>'
                    . BiSafeHtml::expandCell($v) . '</dd></div>';
            }
        }
        $html .= '</dl>';
        return $html;
    }

    /**
     * Safe chart shell: div + JSON payload (ECharts boots from bi.js after inject).
     *
     * @param array<string,mixed> $sec
     */
    public static function chartHtml(array $sec): string
    {
        $options = is_array($sec['options'] ?? null) ? $sec['options'] : [];
        $height = strtolower((string)($options['height'] ?? 'm'));
        if (!in_array($height, ['s', 'm', 'l'], true)) {
            $height = 'm';
        }
        $payload = [
            'chart_type' => (string)($sec['chart_type'] ?? 'line'),
            'labels' => is_array($sec['labels'] ?? null) ? array_values($sec['labels']) : [],
            'datasets' => is_array($sec['datasets'] ?? null) ? array_values($sec['datasets']) : [],
            'percent_axis' => is_array($sec['percent_axis'] ?? null) ? $sec['percent_axis'] : null,
            'options' => $options,
            'gauge' => is_array($sec['gauge'] ?? null) ? $sec['gauge'] : null,
            'special' => is_array($sec['special'] ?? null) ? $sec['special'] : null,
            'point_links' => is_array($sec['point_links'] ?? null) ? $sec['point_links'] : null,
            'point_colors' => is_array($sec['point_colors'] ?? null) ? array_values($sec['point_colors']) : null,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
        if ($json === false) {
            $json = '{"chart_type":"line","labels":[],"datasets":[]}';
        }
        return '<div class="bi-chart-wrap bi-chart-h-' . e($height) . '">'
            . '<div class="bi-chart-host" role="img" aria-label="' . e((string)($sec['title'] ?? t('bi.chart.title'))) . '"></div>'
            . '<script type="application/json" class="bi-chart-data">' . $json . '</script>'
            . '</div>';
    }

    public static function pctSuffixHtml(?float $pct): string
    {
        if ($pct === null || !class_exists('BiRecipeEngine', false)) {
            return '';
        }
        $s = BiRecipeEngine::formatPct($pct);
        if ($s === '') {
            return '';
        }
        return ' <span class="bi-metric-pct">' . e($s) . '</span>';
    }

    /**
     * @param list<array{id?:string,label?:string,format?:string,bar?:bool,heat?:bool,pct_of?:string,has_link?:bool}> $columns
     * @param list<array<string,mixed>> $rows
     * @param array<string,float|int> $colMax
     * @param array<string,float|int> $colMin
     */
    public static function tableHtml(array $columns, array $rows, array $colMax = [], array $colMin = []): string
    {
        if ($columns === []) {
            return '<p class="muted">' . e(t('bi.empty.table')) . '</p>';
        }
        $html = '<div class="bi-table-wrap"><table class="bi-table"><thead><tr>';
        foreach ($columns as $col) {
            $html .= '<th>' . e((string)($col['label'] ?? $col['id'] ?? '')) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        if ($rows === []) {
            $html .= '<tr><td colspan="' . count($columns) . '" class="muted">' . e(t('bi.empty.rows')) . '</td></tr>';
        } else {
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $cellLinks = is_array($row['_cell_links'] ?? null) ? $row['_cell_links'] : [];
                $html .= '<tr>';
                foreach ($columns as $col) {
                    $id = (string)($col['id'] ?? '');
                    $fmt = strtolower((string)($col['format'] ?? ''));
                    if ($fmt === 'user_badge') {
                        $userField = (string)($col['user_field'] ?? $id);
                        $uid = (int)($row[$userField] ?? 0);
                        $badge = class_exists('UsersRepository', false)
                            ? UsersRepository::badgeHtml($uid, !empty($col['user_link']), true)
                            : e('[' . $uid . ']');
                        $suffixField = (string)($col['suffix_field'] ?? '');
                        $suffix = $suffixField !== '' ? BiSafeHtml::expandCell($row[$suffixField] ?? '') : '';
                        $html .= '<td>' . $badge . ($suffix !== '' ? ' ' . $suffix : '') . '</td>';
                        continue;
                    }
                    $raw = $row[$id] ?? '';
                    $cell = self::formatValue($raw, $fmt);
                    $pctOf = trim((string)($col['pct_of'] ?? ''));
                    if ($pctOf !== '' && class_exists('BiRecipeEngine', false)) {
                        $pct = BiRecipeEngine::pctOf(
                            (float)(is_numeric($row[$id] ?? null) ? $row[$id] : 0),
                            (float)(is_numeric($row[$pctOf] ?? null) ? $row[$pctOf] : 0)
                        );
                        $cell .= self::pctSuffixHtml($pct);
                    }
                    if (!empty($col['bar']) && is_numeric($raw) && isset($colMax[$id]) && (float)$colMax[$id] > 0) {
                        $pctBar = max(0.0, min(100.0, (float)$raw / (float)$colMax[$id] * 100.0));
                        $cell = '<div class="bi-cell-bar"><span class="bi-cell-bar-fill" style="--bi-bar:' . e((string)round($pctBar, 2)) . '%"></span>'
                            . '<span class="bi-cell-bar-val">' . $cell . '</span></div>';
                    }
                    $tdClass = '';
                    $tdStyle = '';
                    if (!empty($col['heat']) && is_numeric($raw) && isset($colMax[$id])) {
                        $min = (float)($colMin[$id] ?? 0);
                        $max = (float)$colMax[$id];
                        $t = $max > $min ? ((float)$raw - $min) / ($max - $min) : 0.5;
                        $t = max(0.0, min(1.0, $t));
                        $alpha = round(0.08 + $t * 0.35, 3);
                        $tdStyle = 'background:rgba(56,189,248,' . $alpha . ')';
                        $tdClass = ' bi-cell-heat';
                    }
                    if (isset($cellLinks[$id]['href'])) {
                        $cell = self::outboundA((string)$cellLinks[$id]['href'], $cell, (string)($cellLinks[$id]['label'] ?? ''), false);
                    }
                    $html .= '<td class="' . trim($tdClass) . '"' . ($tdStyle !== '' ? ' style="' . e($tdStyle) . '"' : '') . '>' . $cell . '</td>';
                }
                $html .= '</tr>';
            }
        }
        $html .= '</tbody></table></div>';
        return $html;
    }

    /**
     * @param mixed $value
     */
    public static function formatValue($value, string $format): string
    {
        $format = strtolower(trim($format));
        if ($format === '' || !is_numeric($value)) {
            return BiSafeHtml::expandCell($value);
        }
        $n = (float)$value;
        switch ($format) {
            case 'int':
                return e(number_format((float)round($n), 0, '.', ' '));
            case 'money':
                return e(number_format($n, 2, '.', ' '));
            case 'dec1':
                return e(number_format($n, 1, '.', ' '));
            case 'pct':
                return e(class_exists('BiRecipeEngine', false) ? BiRecipeEngine::formatPct($n) : (string)$n . '%');
            default:
                return BiSafeHtml::expandCell($value);
        }
    }

    /**
     * @param list<array{href?:string,label?:string}> $links
     */
    private static function linksHtml(array $links): string
    {
        if ($links === []) {
            return '';
        }
        $html = '<div class="bi-section-links">';
        foreach ($links as $link) {
            if (!is_array($link) || empty($link['href'])) {
                continue;
            }
            $label = (string)($link['label'] ?? t('bi.link.open'));
            $html .= self::outboundA((string)$link['href'], e($label) . ' <span class="bi-ext" aria-hidden="true">↗</span>', $label, true);
        }
        $html .= '</div>';
        return $html;
    }

    private static function outboundA(string $href, string $innerHtml, string $title, bool $btn): string
    {
        $class = $btn ? 'bi-out-link bi-out-btn' : 'bi-out-link';
        return '<a class="' . $class . '" href="' . e($href) . '" target="_blank" rel="noopener" data-nav-no-ret title="'
            . e($title) . '">' . $innerHtml . '</a>';
    }
}
