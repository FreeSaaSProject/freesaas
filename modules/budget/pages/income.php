<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$in = $isPost ? $_POST : $_GET;
if ($isPost && $in === []) {
    // JSON body of an agent call (session op)
    $body = json_decode(request_raw_body(), true);
    $in = is_array($body) ? $body : [];
    $_REQUEST = $in + $_REQUEST;
}
$ym = isset($in['ym']) && preg_match('/^\d{4}-\d{2}$/', (string)$in['ym']) ? (string)$in['ym'] : date('Y-m');
$mode = (string)($in['mode'] ?? 'month') === 'weeks' ? 'weeks' : 'month';
$week = BudgetPeriods::weekStart(isset($in['week']) && (string)$in['week'] !== '' ? (string)$in['week'] : date('Y-m-d'));
// the selected week must be a week of the plan month (month_basis: clipped calendar weeks, or Thursday weeks)
$weekOk = false;
foreach (BudgetIncomePlansRepository::monthWeeks($ym, BudgetBranch::requestId()) as $w) {
    if ($w['week_start'] === $week) {
        $weekOk = true;
        break;
    }
}
if (!$weekOk) {
    $week = BudgetPeriods::weekStart($ym . '-15');
}

$branchActive = BudgetBranch::isActive();
$branchId = BudgetBranch::requestId();
$branchQs = $branchActive ? '&branch=' . ($branchId === BudgetBranch::ALL ? 'all' : (string)$branchId) : '';
$canEdit = Auth::can('budget.edit') && BudgetBranch::canWrite($branchId);
$selfUrl = static function (string $periodYm, string $m, ?string $weekStart = null) use ($branchQs): string {
    $url = '/budget/income?ym=' . rawurlencode($periodYm) . '&mode=' . rawurlencode($m);
    if ($m === 'weeks' && $weekStart !== null) {
        $url .= '&week=' . rawurlencode($weekStart);
    }
    return $url . $branchQs;
};

if ($isPost) {
    if (!Auth::can('budget.edit')) {
        if ($wantsJson) {
            AgentHttp::error(t('core.common.forbidden'), 403);
            return;
        }
        http_response_code(403);
        View::render('error', ['title' => t('core.common.forbidden'), 'message' => t('core.common.forbidden')]);
        return;
    }
    $action = (string)($in['action'] ?? 'save');
    $req = [
        'mode' => (string)($in['mode'] ?? 'month'),
        'week' => (string)($in['week_start'] ?? $in['week'] ?? ''),
    ];
    if ($action === 'autofill') {
        $req += [
            'autofill' => 1,
            'base' => (string)($in['base'] ?? 'prev_month'),
            'uplift_pct' => $in['uplift_pct'] ?? 0,
            'empty_only' => $in['empty_only'] ?? 1,
        ];
    } elseif ($action === 'save_cell') {
        $metricId = trim((string)($in['metric_id'] ?? ''));
        $value = $in['value'] ?? $in['plan_amount'] ?? $in['amount'] ?? 0;
        $req['metric_id'] = $metricId;
        if ((string)($in['field'] ?? 'amount') === 'count') {
            $weekStart = BudgetPeriods::weekStart($req['week'] !== '' ? $req['week'] : $week);
            $lines = BudgetIncomePlansRepository::effectiveLines($ym, $req['mode'] === 'weeks' ? 'weeks' : 'month', $weekStart, $branchId);
            $req['plan_amount'] = (float)($lines[$metricId]['plan_amount'] ?? 0);
            $req['plan_count'] = $value;
        } else {
            $req['plan_amount'] = $value;
            if (isset($in['plan_count'])) {
                $req['plan_count'] = $in['plan_count'];
            }
        }
    } elseif ($action === 'purge') {
        $req['purge'] = 1;
    } else {
        $req['lines'] = is_array($in['lines'] ?? null) ? $in['lines'] : [];
        $req['merge'] = !array_key_exists('merge', $in) || !empty($in['merge']) ? 1 : 0;
        if (array_key_exists('note', $in)) {
            $req['note'] = (string)$in['note'];
        }
    }
    $res = BudgetIncomeAgent::save($ym, $branchId, $req);
    if ($wantsJson) {
        AgentHttp::emit($res, (int)($res['http'] ?? 200));
        return;
    }
    if (empty($res['ok'])) {
        flash_set('warn', (string)($res['error'] ?? t('core.common.forbidden')));
    } elseif ($action === 'autofill') {
        flash_set('ok', t('budget.income.autofill_done', [
            'filled' => (string)(int)($res['filled'] ?? 0),
            'base' => (string)($res['base_ym'] ?? ''),
        ]));
        $_SESSION['budget_income_reasons'] = is_array($res['reasons'] ?? null) ? $res['reasons'] : [];
    } elseif ($action === 'purge') {
        flash_set('ok', t('budget.income.purged', ['ym' => $ym]));
    } else {
        flash_set('ok', t('budget.income.saved', ['ym' => $ym]));
    }
    redirect($selfUrl($ym, $mode, $week));
    return;
}

$notices = BudgetBranch::notices($branchId);
$agentData = static function (string $op, array $data) use ($ym, $mode, $week, $branchId): array {
    $p = EventBus::emit('budget.agent.payload', [
        'op' => $op,
        'params' => ['ym' => $ym, 'mode' => $mode, 'week' => $week, 'branch_id' => $branchId],
        'data' => $data,
    ]);
    return is_array($p['data'] ?? null) ? $p['data'] : $data;
};

if ($wantsJson) {
    $data = $mode === 'weeks' ? BudgetIncomeAgent::weeks($ym, $branchId, $week) : BudgetIncomeAgent::get($ym, $branchId);
    $http = (int)($data['http'] ?? 200);
    $data = $agentData($mode === 'weeks' ? 'budget.income.weeks' : 'budget.income.get', $data + [
        'mode' => $mode,
        'notices' => $notices,
        'can_edit' => $canEdit,
    ]);
    AgentHttp::emit($data, $http);
    return;
}

$ready = BudgetIncomePlansRepository::ready();
$monthLabel = static function (string $periodYm): string {
    return t('budget.month.' . (int)substr($periodYm, 5, 2)) . ' ' . substr($periodYm, 0, 4);
};
$reasons = [];
if (!empty($_SESSION['budget_income_reasons']) && is_array($_SESSION['budget_income_reasons'])) {
    $reasons = $_SESSION['budget_income_reasons'];
    unset($_SESSION['budget_income_reasons']);
}
$monthPlan = $ready ? BudgetIncomePlansRepository::findMonth($ym, $branchId) : null;
$budgetPlan = BudgetPlan::find($ym, $branchId);
$ymTs = (int)strtotime($ym . '-01 12:00:00');

View::render('income', [
    'title' => t('budget.income.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('budget.income.title'), 'href' => '/budget/income' . ($branchQs !== '' ? '?' . ltrim($branchQs, '&') : '')],
        ['label' => $monthLabel($ym), 'current' => true],
    ]),
    'flash' => flash_take(),
    'notices' => $notices,
    'ready' => $ready,
    'periodYm' => $ym,
    'mode' => $mode,
    'week' => $week,
    'branchId' => $branchId,
    'branchQs' => $branchQs,
    'branchOptions' => $branchActive ? BudgetBranch::options() : [],
    'canEdit' => $canEdit && $ready,
    'facts' => BudgetIncomeFacts::collectMonth($ym, $branchId),
    'monthPlan' => $monthPlan,
    'planLines' => is_array($monthPlan['lines'] ?? null) ? $monthPlan['lines'] : [],
    'weekMatrix' => $mode === 'weeks' && $ready ? BudgetIncomePlansRepository::weekMatrix($ym, $branchId) : null,
    'link' => BudgetIncomeLink::check($ym, $branchId),
    'servicesRevenue' => $ready ? BudgetIncomePlansRepository::monthServicesRevenue($ym, $branchId) : null,
    'planTarget' => $budgetPlan !== null ? (float)$budgetPlan['target_revenue'] : null,
    'reasons' => $reasons,
    'urlPrev' => $selfUrl(date('Y-m', (int)strtotime('-1 month', $ymTs)), $mode),
    'urlNext' => $selfUrl(date('Y-m', (int)strtotime('+1 month', $ymTs)), $mode),
    'urlMonth' => $selfUrl($ym, 'month'),
    'urlWeeks' => $selfUrl($ym, 'weeks', $week),
], 'layout', 'budget');
