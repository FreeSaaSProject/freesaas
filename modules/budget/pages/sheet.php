<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$branchId = BudgetBranch::requestId();
$branchActive = BudgetBranch::isActive();
$canEdit = Auth::can('budget.edit') && BudgetBranch::canWrite($branchId);

$hasYm = isset($_REQUEST['ym']) && preg_match('/^\d{4}-\d{2}$/', (string)$_REQUEST['ym']);
$periodYm = $hasYm ? (string)$_REQUEST['ym'] : date('Y-m');
$mode = (string)($_REQUEST['mode'] ?? '');
if (!in_array($mode, ['year', 'month', 'weeks'], true)) {
    // HTML opens on the year; a bare ?ym= or an agent call without mode keeps the month sheet.
    $mode = ($hasYm || $wantsJson) && !isset($_REQUEST['year']) ? 'month' : 'year';
}
if ($mode === 'month' && !$wantsJson) {
    $mode = 'weeks'; // the month is always shown opened by weeks
}
$year = isset($_REQUEST['year']) ? (int)$_REQUEST['year'] : (int)substr($periodYm, 0, 4);
if ($year < 2000 || $year > 2100) {
    $year = (int)date('Y');
}

$basePath = '/budget';
$branchQs = $branchActive ? '&branch=' . ($branchId === BudgetBranch::ALL ? 'all' : (string)$branchId) : '';
$monthUrl = static function (string $ym, string $m) use ($basePath, $branchQs): string {
    return $basePath . '?ym=' . rawurlencode($ym) . '&mode=' . rawurlencode($m) . $branchQs;
};
$yearUrl = static function (int $y) use ($basePath, $branchQs): string {
    return $basePath . '?year=' . $y . $branchQs;
};
$monthLabel = static function (string $ym): string {
    return t('budget.month.' . (int)substr($ym, 5, 2)) . ' ' . substr($ym, 0, 4);
};
$agentData = static function (string $op, array $data) use ($mode, $periodYm, $year, $branchId): array {
    $p = EventBus::emit('budget.agent.payload', [
        'op' => $op,
        'params' => ['mode' => $mode, 'ym' => $periodYm, 'year' => $year, 'branch_id' => $branchId],
        'data' => $data,
    ]);
    return is_array($p['data'] ?? null) ? $p['data'] : $data;
};
$opId = rtrim(request_path(), '/') === '/budget/be' ? 'budget.be' : 'budget.sheet';
$thisWeek = BudgetPeriods::weekStart(date('Y-m-d'));
$thisWeekYm = BudgetPeriods::basis(null, ['ym' => date('Y-m'), 'branch_id' => $branchId]) === 'weeks'
    ? date('Y-m', (int)strtotime($thisWeek . ' +3 days'))
    : date('Y-m');
$notices = BudgetBranch::notices($branchId);

$view = [
    'notices' => $notices,
    'mode' => $mode,
    'year' => $year,
    'periodYm' => $periodYm,
    'canEdit' => $canEdit,
    'branchId' => $branchId,
    'branchOptions' => $branchActive ? BudgetBranch::options() : [],
    'urlThisMonth' => $monthUrl(date('Y-m'), 'weeks'),
    'urlThisWeek' => $monthUrl($thisWeekYm, 'weeks') . '#week-' . $thisWeek,
    'urlYear' => $yearUrl($mode === 'year' ? $year : (int)substr($periodYm, 0, 4)),
    'urlWeeks' => $monthUrl($mode === 'year' ? ($year === (int)date('Y') ? date('Y-m') : $year . '-01') : $periodYm, 'weeks'),
    'branchQs' => $branchQs,
];

if ($mode === 'year') {
    $history = BudgetHistory::year($year, $branchId);
    $blocks = (array)($history['blocks'] ?? []);
    if ($wantsJson) {
        unset($history['blocks']['html']);
        AgentHttp::emit($agentData($opId, ['ok' => true, 'mode' => 'year', 'branch_id' => $branchId, 'notices' => $notices] + $history));
        return;
    }
    View::render('sheet', $view + [
        'flash' => flash_take(),
        'title' => t('budget.be.title'),
        'breadcrumbs' => Breadcrumbs::withHome([
            ['label' => t('budget.be.title'), 'current' => true, 'plain' => true],
        ]),
        'history' => $history,
        'blocks' => $blocks,
        'years' => BudgetHistory::years($branchId),
        'urlPrev' => $yearUrl($year - 1),
        'urlNext' => $yearUrl($year + 1),
    ], 'layout', 'budget');
    return;
}

$be = BudgetBreakEven::snapshot($periodYm, $branchId);
$monthPlan = BudgetPlan::find($periodYm, $branchId);
$period = $mode === 'weeks' ? BudgetHistory::weeks($periodYm, $branchId) : BudgetHistory::month($periodYm, $branchId);
$blocks = (array)($period['blocks'] ?? []);

if ($wantsJson) {
    $monthSheet = BudgetSheet::monthSheet($periodYm, $branchId);
    $weekSheet = $mode === 'weeks'
        ? BudgetSheet::weekSheet($periodYm, $branchId)
        : ['weeks' => [], 'rows' => [], 'plan_revenue' => 0, 'fact_revenue' => 0, 'delta_revenue' => 0];
    unset($period['blocks']);
    AgentHttp::emit($agentData($opId, [
        'ok' => true,
        'branch_id' => $branchId,
        'notices' => $notices,
        'be' => $be,
        'target_revenue' => (float)($be['target_revenue'] ?? 0),
        'tbu' => [
            'be_revenue' => (float)($be['be_revenue'] ?? 0),
            'target_revenue' => (float)($be['target_revenue'] ?? 0),
            'fixed_opex' => (float)($be['fixed_opex'] ?? 0),
            'var_pct' => (float)($be['var_pct'] ?? 0),
        ],
        'month_plan' => $monthPlan,
        'period_ym' => $periodYm,
        'mode' => $mode,
        'month_sheet' => $monthSheet,
        'week_sheet' => $weekSheet,
        'matrix' => $period,
        'blocks' => ['data' => $blocks['data'] ?? [], 'meta' => $blocks['meta'] ?? [], 'totals' => $blocks['totals'] ?? []],
        'drilldown' => [
            'moves_list' => '/ledger/moves',
            'query' => ['type_ids', 'direction', 'date_from', 'date_to'],
            'note' => 'Article rows carry article_ids; the fact of a cell is the DPS of the article types over the column dates',
        ],
    ]));
    return;
}

$ymTs = (int)strtotime($periodYm . '-01 12:00:00');
$crumbs = [
    ['label' => t('budget.be.title'), 'href' => $yearUrl((int)substr($periodYm, 0, 4))],
    ['label' => $monthLabel($periodYm), 'current' => true, 'plain' => true],
];

View::render('sheet', $view + [
    'flash' => flash_take(),
    'title' => $monthLabel($periodYm),
    'breadcrumbs' => Breadcrumbs::withHome($crumbs),
    'be' => $be,
    'monthPlan' => $monthPlan,
    'planState' => BudgetPlan::state($periodYm, null, $branchId),
    'period' => $period,
    'blocks' => $blocks,
    'urlPrev' => $monthUrl(date('Y-m', (int)strtotime('-1 month', $ymTs)), $mode),
    'urlNext' => $monthUrl(date('Y-m', (int)strtotime('+1 month', $ymTs)), $mode),
], 'layout', 'budget');
