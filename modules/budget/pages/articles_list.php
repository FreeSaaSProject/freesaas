<?php
declare(strict_types=1);

if (!AgentHttp::wantsJson()) {
    redirect(Auth::capability('SUPERADMIN_ACCESS') ? '/budget/settings#articles' : '/budget');
}
$items = BudgetArticlesRepository::listAll(false);
$data = ['ok' => true, 'items' => $items, 'total' => count($items)];
$p = EventBus::emit('budget.agent.payload', ['op' => 'budget.articles.list', 'params' => [], 'data' => $data]);
AgentHttp::emit(is_array($p['data'] ?? null) ? $p['data'] : $data);
