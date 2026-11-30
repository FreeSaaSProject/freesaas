<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$src = $isPost ? $_POST : $_GET;
$ym = (string)($src['ym'] ?? '');
if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
    $ym = BudgetPlan::nextMonth();
}
$window = (string)($src['window'] ?? '');
if (!in_array($window, BudgetAnalytics::WINDOWS, true)) {
    $window = BudgetSettings::analyticsWindow();
}
$variant = (string)($src['variant'] ?? '');
if (!in_array($variant, BudgetScenarios::VARIANTS, true)) {
    $variant = '';
}

$branchActive = BudgetBranch::isActive();
$branchId = BudgetBranch::requestId();
if ($branchId === BudgetBranch::ALL) {
    // «All branches» is a read-only sum; a plan is always written for one level.
    $branchId = 0;
}
$canWrite = BudgetBranch::canWrite($branchId);
$branchQs = $branchActive ? '&branch=' . $branchId : '';

$planInput = (string)BudgetSettings::get('plan_input', ['ym' => $ym, 'branch_id' => $branchId]);
if (!in_array($planInput, ['pct', 'amount', 'both'], true)) {
    $planInput = 'both';
}
$num = static function ($v): float {
    return (float)str_replace([',', ' '], ['.', ''], trim((string)$v));
};
/** Line mode allowed by the plan_input setting. */
$lineMode = static function (string $raw) use ($planInput): string {
    if ($planInput !== 'both') {
        return $planInput;
    }
    return $raw === 'amount' ? 'amount' : 'pct';
};
/**
 * Draft lines from a request (mode[a], pct[a], amount[a]); null when the request carries none.
 *
 * @param array<string,mixed> $in
 * @return array<int,array{mode:string,pct:string,amount:string}>|null
 */
$readDraft = static function (array $in) use ($lineMode): ?array {
    $pct = is_array($in['pct'] ?? null) ? $in['pct'] : [];
    $amount = is_array($in['amount'] ?? null) ? $in['amount'] : [];
    $mode = is_array($in['mode'] ?? null) ? $in['mode'] : [];
    if ($pct === [] && $amount === []) {
        return null;
    }
    $out = [];
    foreach (array_keys($pct + $amount + $mode) as $aid) {
        $aid = (int)$aid;
        if ($aid < 1) {
            continue;
        }
        $out[$aid] = [
            'mode' => $lineMode((string)($mode[$aid] ?? (isset($pct[$aid]) || !isset($amount[$aid]) ? 'pct' : 'amount'))),
            'pct' => (string)($pct[$aid] ?? '0'),
            'amount' => (string)($amount[$aid] ?? '0'),
        ];
    }
    return $out;
};

$error = '';
if ($isPost) {
    $lines = [];
    foreach ($readDraft($_POST) ?? [] as $aid => $ln) {
        $lines[$aid] = ['mode' => $ln['mode'], 'pct' => $num($ln['pct']), 'amount' => $num($ln['amount'])];
    }
    try {
        if (!$canWrite) {
            throw new RuntimeException(t('budget.branch.err.forbidden'));
        }
        $res = BudgetPlan::save($ym, $lines, [
            'branch_id' => $branchId,
            'variant' => $variant,
            'target_revenue' => $num($_POST['target'] ?? '0'),
            'note' => (string)($_POST['note'] ?? ''),
            'confirm' => !empty($_POST['confirm']),
            'context' => $wantsJson ? 'agent' : 'ui',
        ]);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'branch_id' => $branchId] + $res);
            return;
        }
        $flash = trim((string)($res['flash'] ?? ''));
        flash_set('ok', $flash !== '' ? $flash : t('budget.plan.saved', ['ym' => $ym]));
        $to = (string)($res['redirect'] ?? '');
        if (!preg_match('#^/(?![/\\\\])#', $to)) {
            $to = '/budget?ym=' . rawurlencode($ym) . '&mode=weeks' . $branchQs;
        }
        redirect($to);
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
            return;
        }
    }
}

$guard = BudgetPlan::guard($ym, null, $branchId);
$analysis = BudgetAnalytics::compute($window, null, $branchId);
$shift = BudgetSettings::variantShiftPct();
$variants = BudgetScenarios::variants($analysis, $shift);
$existing = BudgetPlan::find($ym, $branchId);

$articles = [];
foreach (BudgetArticlesRepository::listAll(true) as $a) {
    $articles[(int)$a['id']] = $a;
}
$rows = [];
foreach ((array)$analysis['rows'] as $r) {
    $a = $articles[(int)$r['article_id']] ?? [];
    $scope = (string)($a['scope'] ?? 'any');
    if ($branchId > 0 && $scope === 'network') {
        continue; // planned only on the network level
    }
    $rows[] = $r + [
        'id' => (int)$r['article_id'],
        'section' => (string)($a['section'] ?? ''),
        'scope' => $scope,
    ];
}
/** Initial mode of a line filled from a variant: fixed articles hold their sum, variable ones their share. */
$defaultMode = static function (array $r) use ($planInput): string {
    if ($planInput !== 'both') {
        return $planInput;
    }
    return (string)($r['behavior'] ?? 'var') === 'fixed' ? 'amount' : 'pct';
};

$values = [];
// A draft (failed POST, or the averaging window changed with unsaved input) wins over everything else.
$draft = $readDraft($src);
if ($draft !== null && (!$isPost || $error !== '')) {
    $values = $draft;
} elseif ($variant !== '' || $existing === null) {
    $v = $variants[$variant !== '' ? $variant : 'base'] ?? ['lines' => []];
    foreach ($rows as $r) {
        $aid = (int)$r['article_id'];
        $ln = $v['lines'][$aid] ?? ['pct' => 0, 'amount' => 0];
        $values[$aid] = ['mode' => $defaultMode($r), 'pct' => (string)$ln['pct'], 'amount' => (string)round((float)$ln['amount'])];
    }
} else {
    foreach ($existing['lines'] as $aid => $ln) {
        $values[(int)$aid] = [
            'mode' => $lineMode((string)($ln['mode'] ?? 'pct')),
            'pct' => (string)$ln['pct'],
            'amount' => (string)round((float)$ln['amount'], 2),
        ];
    }
}
foreach ($rows as $r) {
    $aid = (int)$r['article_id'];
    if (!isset($values[$aid])) {
        $values[$aid] = ['mode' => $defaultMode($r), 'pct' => '0', 'amount' => '0'];
    }
}

$target = $variant !== ''
    ? (float)$variants[$variant]['revenue']
    : ($existing !== null && (float)$existing['target_revenue'] > 0 ? (float)$existing['target_revenue'] : (float)$variants['base']['revenue']);
if ($draft !== null && isset($src['target'])) {
    $target = $num($src['target']);
}

$months = [];
$cur = (int)strtotime(date('Y-m-01'));
for ($i = -1; $i <= 12; $i++) {
    $m = date('Y-m', (int)strtotime(($i >= 0 ? '+' : '') . $i . ' month', $cur));
    if (BudgetPlan::state($m, null, $branchId) !== BudgetPlan::STATE_PAST) {
        $months[] = $m;
    }
}
if (!in_array($ym, $months, true)) {
    $months[] = $ym;
}
sort($months);

$revisions = BudgetPlan::revisions($ym, $branchId);
if ($wantsJson) {
    $data = [
        'ok' => true,
        'ym' => $ym,
        'branch_id' => $branchId,
        'can_write' => $canWrite,
        'plan_input' => $planInput,
        'variant' => $variant,
        'target' => $target,
        'values' => $values,
        'existing' => $existing,
        'variants' => $variants,
        'guard' => $guard,
        'revisions' => $revisions,
        'notices' => BudgetBranch::notices($branchId),
    ];
    $p = EventBus::emit('budget.agent.payload', [
        'op' => 'budget.plan.get',
        'params' => ['ym' => $ym, 'branch_id' => $branchId, 'window' => $window, 'variant' => $variant],
        'data' => $data,
    ]);
    AgentHttp::emit(is_array($p['data'] ?? null) ? $p['data'] : $data);
    return;
}
$branchOptions = [];
if ($branchActive) {
    foreach (BudgetBranch::options() as $opt) {
        if ((int)$opt['id'] !== BudgetBranch::ALL) {
            $branchOptions[] = $opt;
        }
    }
}
View::render('plan_edit', [
    'title' => t('budget.plan.edit_title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('budget.be.title'), 'href' => '/budget?year=' . substr($ym, 0, 4) . $branchQs],
        ['label' => t('budget.month.' . (int)substr($ym, 5, 2)) . ' ' . substr($ym, 0, 4), 'href' => '/budget?ym=' . rawurlencode($ym) . '&mode=weeks' . $branchQs],
        ['label' => t('budget.plan.edit_title'), 'current' => true],
    ]),
    'analysis' => $analysis,
    'variants' => $variants,
    'shift' => $shift,
    'ym' => $ym,
    'window' => $window,
    'variant' => $variant,
    'target' => $target,
    'months' => $months,
    'rows' => $rows,
    'values' => $values,
    'existing' => $existing,
    'error' => $error,
    'guard' => $guard,
    'revisions' => $revisions,
    'planInput' => $planInput,
    'branchId' => $branchId,
    'branchOptions' => $branchOptions,
    'branchQs' => $branchQs,
    'canWrite' => $canWrite,
    'notices' => BudgetBranch::notices($branchId),
], 'layout', 'budget');
