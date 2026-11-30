<?php
declare(strict_types=1);

$year = (int)($_GET['year'] ?? date('Y'));
if ($year < 2000 || $year > 2100) {
    $year = (int)date('Y');
}
$branchId = BudgetBranch::requestId();
if (!AgentHttp::wantsJson()) {
    $branchQs = BudgetBranch::isActive() ? '&branch=' . ($branchId === BudgetBranch::ALL ? 'all' : (string)$branchId) : '';
    redirect('/budget?year=' . $year . $branchQs);
}
$data = ['ok' => true, 'branch_id' => $branchId, 'notices' => BudgetBranch::notices($branchId)] + BudgetHistory::year($year, $branchId);
$p = EventBus::emit('budget.agent.payload', [
    'op' => 'budget.history',
    'params' => ['year' => $year, 'branch_id' => $branchId],
    'data' => $data,
]);
AgentHttp::emit(is_array($p['data'] ?? null) ? $p['data'] : $data);
