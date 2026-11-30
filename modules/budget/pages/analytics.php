<?php
declare(strict_types=1);

$window = (string)($_GET['window'] ?? '');
if (!in_array($window, BudgetAnalytics::WINDOWS, true)) {
    $window = BudgetSettings::analyticsWindow();
}
$branchId = BudgetBranch::requestId();
if (!AgentHttp::wantsJson()) {
    $branchQs = BudgetBranch::isActive() && $branchId !== BudgetBranch::ALL ? '&branch=' . $branchId : '';
    redirect('/budget/plan/edit?window=' . rawurlencode($window) . $branchQs . '#reference');
}
$analysis = BudgetAnalytics::compute($window, null, $branchId);
$shift = BudgetSettings::variantShiftPct();
$data = [
    'ok' => true,
    'branch_id' => $branchId,
    'shift_pct' => $shift,
    'analysis' => $analysis,
    'variants' => BudgetScenarios::variants($analysis, $shift),
];
$p = EventBus::emit('budget.agent.payload', [
    'op' => 'budget.analytics',
    'params' => ['window' => $window, 'branch_id' => $branchId],
    'data' => $data,
]);
AgentHttp::emit(is_array($p['data'] ?? null) ? $p['data'] : $data);
