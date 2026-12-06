<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

$year = (int)($_GET['year'] ?? 0);
$showZeros = isset($_GET['show_zeros']) && (string)$_GET['show_zeros'] !== '0' && (string)$_GET['show_zeros'] !== '';

$branchId = isset($_GET['branch_id']) && (string)$_GET['branch_id'] !== ''
    ? (int)$_GET['branch_id']
    : null;
if ($branchId === null && class_exists('BranchContext', false) && BranchContext::isActive()) {
    $curB = BranchContext::currentBranchId();
    if ($curB > 0) {
        $branchId = $curB;
    }
}

$opts = [];
if ($branchId !== null) {
    $opts['branch_id'] = $branchId;
}

$report = FinanceBalanceRepository::buildDirections($year, $opts);

$lq = ListQuery::resolve([
    'list_id' => 'finance_directions',
    'allowed' => [
        'name' => 'name',
        'revenue' => 'revenue',
        'direct' => 'direct',
        'direct_materials' => 'direct_materials',
        'allocated' => 'allocated',
        'contribution' => 'contribution',
        'margin' => 'margin',
        'share' => 'share',
    ],
    'default' => 'contribution',
    'default_dir' => 'desc',
]);
$sort = (string)$lq['sort'];
$dir = (string)$lq['dir'];

$summary = is_array($report['summary'] ?? null) ? $report['summary'] : [];
// Precompute margin/share for sort (same rules as the view).
$totalContribForSort = 0.0;
foreach ($summary as $row) {
    if (
        !$showZeros
        && (float)($row['revenue'] ?? 0) == 0.0
        && (float)($row['direct'] ?? 0) == 0.0
        && (float)($row['allocated'] ?? 0) == 0.0
        && (float)($row['contribution'] ?? 0) == 0.0
    ) {
        continue;
    }
    $totalContribForSort += (float)($row['contribution'] ?? 0);
}
foreach ($summary as $i => $row) {
    $rev = (float)($row['revenue'] ?? 0);
    $contrib = (float)($row['contribution'] ?? 0);
    $summary[$i]['margin'] = abs($rev) > 0.00001 ? ($contrib / $rev) * 100.0 : null;
    $summary[$i]['share'] = abs($totalContribForSort) > 0.00001
        ? ($contrib / $totalContribForSort) * 100.0
        : null;
}
usort($summary, static function (array $a, array $b) use ($sort, $dir): int {
    $mul = $dir === 'desc' ? -1 : 1;
    if ($sort === 'name') {
        return $mul * strcmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
    }
    $va = $a[$sort] ?? null;
    $vb = $b[$sort] ?? null;
    // Nulls (no margin/share) sink to the end in both directions.
    if ($va === null && $vb === null) {
        return 0;
    }
    if ($va === null) {
        return 1;
    }
    if ($vb === null) {
        return -1;
    }
    return $mul * ((float)$va <=> (float)$vb);
});
$report['summary'] = $summary;

$filters = [];
if ($year > 0) {
    $filters['year'] = $year;
}
if ($showZeros) {
    $filters['show_zeros'] = 1;
}
if ($branchId !== null) {
    $filters['branch_id'] = $branchId;
}
$filters['sort'] = $sort;
$filters['dir'] = $dir;

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'report' => $report,
        'query' => [
            'year' => $year,
            'show_zeros' => $showZeros,
            'branch_id' => $branchId,
            'sort' => $sort,
            'dir' => $dir,
        ],
    ]);
    return;
}

$export = strtolower(trim((string)($_GET['export'] ?? '')));
if ($export === 'xlsx' || $export === 'csv') {
    // csv kept as alias → same .xlsx (BI writer); do not invent a second CSV stack.
    $exportRows = [];
    foreach ($summary as $row) {
        if (
            !$showZeros
            && (float)($row['revenue'] ?? 0) == 0.0
            && (float)($row['direct'] ?? 0) == 0.0
            && (float)($row['allocated'] ?? 0) == 0.0
            && (float)($row['contribution'] ?? 0) == 0.0
        ) {
            continue;
        }
        $exportRows[] = $row;
    }
    DirectionsXlsx::emit($report, $exportRows, $year);
    return;
}

View::render('directions', [
    'title' => t('finance.directions.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('finance.menu.balance'), 'href' => '/finance/balance'],
        ['label' => t('finance.menu.directions'), 'current' => true],
    ]),
    'main_flush' => true,
    'branchId' => $branchId,
    'year' => (int)$report['year'],
    'years' => $report['years'],
    'yStart' => (int)$report['y_start'],
    'yEnd' => (int)$report['y_end'],
    'periodLabels' => $report['period_labels'],
    'periodYears' => $report['period_years'],
    'periodMonths' => $report['period_months'] ?? [],
    'summary' => $report['summary'] ?? [],
    'revenue' => $report['revenue'] ?? [],
    'contribution' => $report['contribution'] ?? [],
    'meta' => $report['meta'] ?? [],
    'rangeFrom' => (int)(($report['meta']['range_from'] ?? 0)),
    'rangeTo' => (int)(($report['meta']['range_to'] ?? 0)),
    'showZeros' => $showZeros,
    'empty' => !empty($report['empty']),
    'sort' => $sort,
    'dir' => $dir,
    'listPath' => '/finance/directions',
    'listFilters' => $filters,
], 'layout', 'finance');
