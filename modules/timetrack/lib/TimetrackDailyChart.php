<?php
declare(strict_types=1);

/**
 * Rolling per-day hours chart for the projects list.
 *
 * Sums human and AI (agent + subagent) time over the projects shown on the page.
 * The window is the last N local days in the app timezone, ending today: the last bar is today
 * (partial). It is deliberately not tied to calendar months.
 *
 * Rendering: if the bi module is enabled, the chart is drawn by the BI chart engine (ECharts, same
 * `.bi-chart-wrap` markup and bi.js as /bi reports). Otherwise a plain inline SVG is used, so timetrack
 * does not require bi.
 */
final class TimetrackDailyChart
{
    public const WINDOW_DAYS = 30;

    private const SVG_W = 900;
    private const SVG_H = 200;
    private const PAD_L = 40;
    private const PAD_R = 8;
    private const PAD_T = 22;
    private const PAD_B = 22;

    /**
     * Local day keys (Y-m-d), oldest first. The last key is the local day of $now.
     *
     * @return list<string>
     */
    public static function dayKeys(DateTimeImmutable $now, int $days = self::WINDOW_DAYS): array
    {
        $days = max(1, min(366, $days));
        $today = $now->setTime(0, 0, 0);
        $keys = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $keys[] = $today->modify('-' . $i . ' days')->format('Y-m-d');
        }
        return $keys;
    }

    /**
     * UTC bounds [from, to) of the window in the DB format used by base_timetrack_entries.
     *
     * @return array{from:string,to:string}
     */
    public static function utcBounds(DateTimeImmutable $now, int $days = self::WINDOW_DAYS): array
    {
        $days = max(1, min(366, $days));
        $today = $now->setTime(0, 0, 0);
        $utc = new DateTimeZone('UTC');
        return [
            'from' => $today->modify('-' . ($days - 1) . ' days')->setTimezone($utc)->format('Y-m-d H:i:s'),
            'to' => $today->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * Assign UTC entry rows to local days. Rows outside $keys are ignored.
     *
     * @param list<array<string,mixed>> $rows keys: TS (UTC DB datetime), ACTOR_KIND, DURATION_SEC
     * @param list<string> $keys local day keys from dayKeys()
     * @return array<string,array{human_sec:int,ai_sec:int}>
     */
    public static function bucketRows(array $rows, DateTimeZone $tz, array $keys): array
    {
        $buckets = [];
        foreach ($keys as $k) {
            $buckets[$k] = ['human_sec' => 0, 'ai_sec' => 0];
        }
        $utc = new DateTimeZone('UTC');
        foreach ($rows as $r) {
            $kind = (string)($r['ACTOR_KIND'] ?? '');
            if ($kind !== 'human' && $kind !== 'agent' && $kind !== 'subagent') {
                continue;
            }
            $ts = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)($r['TS'] ?? ''), $utc);
            if ($ts === false) {
                continue;
            }
            $key = $ts->setTimezone($tz)->format('Y-m-d');
            if (!isset($buckets[$key])) {
                continue;
            }
            $sec = max(0, (int)($r['DURATION_SEC'] ?? 0));
            if ($kind === 'human') {
                $buckets[$key]['human_sec'] += $sec;
            } else {
                $buckets[$key]['ai_sec'] += $sec;
            }
        }
        return $buckets;
    }

    /**
     * @param list<int> $projectIds projects shown on the list page
     * @return array{days:list<array{date:string,human_sec:int,ai_sec:int}>,human_sec:int,ai_sec:int}
     */
    public static function build(array $projectIds, int $viewerId, DateTimeZone $tz, ?DateTimeImmutable $now = null, int $days = self::WINDOW_DAYS): array
    {
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone($tz);
        $keys = self::dayKeys($now, $days);
        $rows = [];
        $ids = [];
        foreach ($projectIds as $pid) {
            $pid = (int)$pid;
            if ($pid > 0) {
                $ids[$pid] = $pid;
            }
        }
        if ($ids !== []) {
            $bounds = self::utcBounds($now, $days);
            $rows = TimetrackRepository::entriesInRange(array_values($ids), $viewerId, $bounds['from'], $bounds['to']);
        }
        $buckets = self::bucketRows($rows, $tz, $keys);

        $series = [];
        $humanSec = 0;
        $aiSec = 0;
        foreach ($keys as $k) {
            $h = $buckets[$k]['human_sec'];
            $a = $buckets[$k]['ai_sec'];
            $series[] = ['date' => $k, 'human_sec' => $h, 'ai_sec' => $a];
            $humanSec += $h;
            $aiSec += $a;
        }
        return ['days' => $series, 'human_sec' => $humanSec, 'ai_sec' => $aiSec];
    }

    /**
     * HTML block for the projects list, or '' when there are no projects to chart.
     *
     * @param list<int> $projectIds
     */
    public static function renderForProjects(array $projectIds, int $viewerId): string
    {
        $hasProjects = false;
        foreach ($projectIds as $pid) {
            if ((int)$pid > 0) {
                $hasProjects = true;
                break;
            }
        }
        if (!$hasProjects) {
            return '';
        }
        $tz = new DateTimeZone(TimetrackConfig::timezone());
        $html = self::render(self::build($projectIds, $viewerId, $tz));
        if ($html !== '') {
            Assets::need('timetrack');
        }
        return $html;
    }

    /**
     * @param array{days:list<array{date:string,human_sec:int,ai_sec:int}>,human_sec:int,ai_sec:int} $series
     */
    public static function render(array $series): string
    {
        $days = $series['days'];
        $n = count($days);
        $hUnit = t('timetrack.hours_short');
        $totalSec = (int)$series['human_sec'] + (int)$series['ai_sec'];
        $todayIdx = $n - 1;
        $todaySec = $n > 0 ? (int)$days[$todayIdx]['human_sec'] + (int)$days[$todayIdx]['ai_sec'] : 0;

        $head = '<div class="tt-chart-head">'
            . '<strong>' . e(t('timetrack.chart.title', ['days' => $n])) . '</strong>'
            . ' <span class="muted">' . e(t('timetrack.chart.total', ['hours' => TimetrackRepository::formatHours($totalSec) . ' ' . $hUnit])) . '</span>'
            . '</div>';
        $todayLine = '<div class="tt-chart-meta"><span class="tt-chart-today-line">'
            . e(t('timetrack.chart.today_line', ['hours' => TimetrackRepository::formatHours($todaySec) . ' ' . $hUnit]))
            . '</span></div>';

        if ($n === 0 || $totalSec <= 0) {
            return '<div class="tt-chart">' . $head
                . '<p class="muted">' . e(t('timetrack.chart.empty', ['days' => $n])) . '</p></div>';
        }

        if (ModuleManager::isEnabled('bi')) {
            return '<div class="tt-chart" data-tt-engine="bi">' . $head . $todayLine . self::biBody($days) . '</div>';
        }

        return '<div class="tt-chart">' . $head
            . '<div class="tt-chart-legend">'
            . '<span><span class="tt-chart-swatch tt-chart-swatch--human"></span>' . e(t('timetrack.actor.human')) . '</span>'
            . '<span><span class="tt-chart-swatch tt-chart-swatch--ai"></span>' . e(t('timetrack.chart.legend_ai')) . '</span>'
            . '</div>'
            . $todayLine
            . self::svgBody($days)
            . '</div>';
    }

    /**
     * BI chart engine markup (same contract as ReportRenderer::chartHtml; bi.js renders it).
     *
     * @param list<array{date:string,human_sec:int,ai_sec:int}> $days
     */
    private static function biBody(array $days): string
    {
        $n = count($days);
        $labels = [];
        $human = [];
        $ai = [];
        foreach ($days as $i => $d) {
            $labels[] = $i === $n - 1 ? t('timetrack.chart.today') : self::dateLabel((string)$d['date'], false);
            $human[] = round((int)$d['human_sec'] / 3600, 2);
            $ai[] = round((int)$d['ai_sec'] / 3600, 2);
        }
        $payload = [
            'chart_type' => 'bar',
            'labels' => $labels,
            'datasets' => [
                ['label' => t('timetrack.actor.human'), 'data' => $human],
                ['label' => t('timetrack.chart.legend_ai'), 'data' => $ai],
            ],
            'percent_axis' => null,
            'options' => ['stacked' => true, 'height' => 's'],
            'gauge' => null,
            'special' => null,
            'point_links' => null,
            'point_colors' => null,
        ];
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS);
        if ($json === false) {
            $json = '{"chart_type":"bar","labels":[],"datasets":[]}';
        }
        Assets::need('bi');
        return '<div class="bi-chart-wrap bi-chart-h-s">'
            . '<div class="bi-chart-host" role="img" aria-label="' . e(t('timetrack.chart.aria')) . '"></div>'
            . '<script type="application/json" class="bi-chart-data">' . $json . '</script>'
            . '</div>';
    }

    /**
     * Plain inline SVG used when bi is not enabled.
     *
     * @param list<array{date:string,human_sec:int,ai_sec:int}> $days
     */
    private static function svgBody(array $days): string
    {
        $hUnit = t('timetrack.hours_short');
        $n = count($days);
        $todayIdx = $n - 1;

        $maxHours = 0.0;
        foreach ($days as $d) {
            $maxHours = max($maxHours, ((int)$d['human_sec'] + (int)$d['ai_sec']) / 3600);
        }
        $yMax = self::niceMax($maxHours);

        $plotW = self::SVG_W - self::PAD_L - self::PAD_R;
        $plotH = self::SVG_H - self::PAD_T - self::PAD_B;
        $base = self::PAD_T + $plotH;
        $slot = $plotW / $n;
        $barW = $slot * 0.62;

        $svg = [];
        $svg[] = '<svg class="tt-chart-svg" viewBox="0 0 ' . self::SVG_W . ' ' . self::SVG_H . '" role="img" aria-label="' . e(t('timetrack.chart.aria')) . '">';

        // Today column band (last column of the rolling window).
        $svg[] = '<rect class="tt-chart-today-band" x="' . self::f(self::PAD_L + $todayIdx * $slot) . '" y="' . self::f(self::PAD_T) . '" width="' . self::f($slot) . '" height="' . self::f($plotH) . '"></rect>';

        // Grid and axis labels.
        foreach ([0.5, 1.0] as $frac) {
            $y = $base - $plotH * $frac;
            $svg[] = '<line class="tt-chart-grid" x1="' . self::PAD_L . '" x2="' . (self::SVG_W - self::PAD_R) . '" y1="' . self::f($y) . '" y2="' . self::f($y) . '"></line>';
            $svg[] = '<text class="tt-chart-axis" x="' . (self::PAD_L - 6) . '" y="' . self::f($y + 4) . '" text-anchor="end">' . e(number_format($yMax * $frac, 1, '.', '')) . '</text>';
        }
        $svg[] = '<line class="tt-chart-base" x1="' . self::PAD_L . '" x2="' . (self::SVG_W - self::PAD_R) . '" y1="' . self::f($base) . '" y2="' . self::f($base) . '"></line>';

        foreach ($days as $i => $d) {
            $hSec = (int)$d['human_sec'];
            $aSec = (int)$d['ai_sec'];
            $hH = $hSec / 3600 / $yMax * $plotH;
            $aH = $aSec / 3600 / $yMax * $plotH;
            $x = self::PAD_L + $i * $slot + ($slot - $barW) / 2;
            $tip = t('timetrack.chart.tip', [
                'date' => self::dateLabel((string)$d['date'], true),
                'human' => TimetrackRepository::formatHours($hSec) . ' ' . $hUnit,
                'ai' => TimetrackRepository::formatHours($aSec) . ' ' . $hUnit,
            ]);
            $svg[] = '<g><title>' . e($tip) . '</title>';
            if ($hH > 0) {
                $svg[] = '<rect class="tt-chart-human" x="' . self::f($x) . '" y="' . self::f($base - $hH) . '" width="' . self::f($barW) . '" height="' . self::f($hH) . '"></rect>';
            }
            if ($aH > 0) {
                $svg[] = '<rect class="tt-chart-ai" x="' . self::f($x) . '" y="' . self::f($base - $hH - $aH) . '" width="' . self::f($barW) . '" height="' . self::f($aH) . '"></rect>';
            }
            $svg[] = '</g>';

            if ($i === $todayIdx && $hSec + $aSec > 0) {
                $cx = $x + $barW / 2;
                $ly = max(14.0, $base - $hH - $aH - 5);
                $svg[] = '<text class="tt-chart-today-val" x="' . self::f($cx) . '" y="' . self::f($ly) . '" text-anchor="middle">' . e(TimetrackRepository::formatHours($hSec + $aSec)) . '</text>';
            }
        }

        // X labels: every 7th day counted from the start, plus the last column (today).
        foreach ($days as $i => $d) {
            $isToday = $i === $todayIdx;
            if (!$isToday && !($i % 7 === 0 && $todayIdx - $i >= 7)) {
                continue;
            }
            $label = $isToday ? t('timetrack.chart.today') : self::dateLabel((string)$d['date'], false);
            $x = self::PAD_L + $i * $slot + $slot / 2;
            $anchor = 'middle';
            if ($isToday) {
                $x = self::SVG_W - self::PAD_R;
                $anchor = 'end';
            }
            $svg[] = '<text class="tt-chart-axis" x="' . self::f($x) . '" y="' . self::f(self::SVG_H - 6) . '" text-anchor="' . $anchor . '">' . e($label) . '</text>';
        }

        $svg[] = '</svg>';
        return implode('', $svg);
    }

    /** Round a value up to 1, 2, 2.5, 5 or 10 times a power of ten (chart axis max). */
    private static function niceMax(float $value): float
    {
        if ($value <= 0) {
            return 1.0;
        }
        $exp = 10 ** floor(log10($value));
        $f = $value / $exp;
        $nice = $f <= 1 ? 1.0 : ($f <= 2 ? 2.0 : ($f <= 2.5 ? 2.5 : ($f <= 5 ? 5.0 : 10.0)));
        return $nice * $exp;
    }

    /** Y-m-d → d.m (axis) or d.m.Y (tooltip). Neutral numeric format for both locales. */
    private static function dateLabel(string $ymd, bool $withYear): string
    {
        $p = explode('-', $ymd);
        if (count($p) !== 3) {
            return $ymd;
        }
        return $withYear ? $p[2] . '.' . $p[1] . '.' . $p[0] : $p[2] . '.' . $p[1];
    }

    private static function f(float $v): string
    {
        return number_format($v, 2, '.', '');
    }
}
