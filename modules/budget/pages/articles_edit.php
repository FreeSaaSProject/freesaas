<?php
declare(strict_types=1);

if (!AgentHttp::wantsJson()) {
    redirect(Auth::capability('SUPERADMIN_ACCESS') ? '/budget/settings#articles' : '/budget');
}
$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;
$row = $isNew ? [
    'id' => 0, 'code' => '', 'name' => '', 'kind' => 'opex', 'section' => '', 'type_id' => 0, 'behavior' => 'var',
    'flag_mkt' => 0, 'scope' => 'any', 'sort' => 100, 'enabled' => 1,
] : BudgetArticlesRepository::find($id);
if ($row === null) {
    AgentHttp::error(t('budget.articles.err.not_found'), 404);
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    // Unknown keys pass through to budget.article.saved subscribers; the repository whitelists its own.
    $post = $_POST;
    unset($post['csrf'], $post['format']);
    $post['code'] = (string)($_POST['code'] ?? ($row['code'] ?? ''));
    $post['name'] = (string)($_POST['name'] ?? ($row['name'] ?? ''));
    $post['kind'] = (string)($_POST['kind'] ?? ($row['kind'] ?? 'opex'));
    $post['type_id'] = array_key_exists('type_id', $_POST) ? (int)$_POST['type_id'] : (int)($row['type_id'] ?? 0);
    $post['sort'] = array_key_exists('sort', $_POST) ? (int)$_POST['sort'] : (int)($row['sort'] ?? 100);
    $post['enabled'] = array_key_exists('enabled', $_POST) ? (!empty($_POST['enabled']) ? 1 : 0) : (int)($row['enabled'] ?? 1);
    $post['flag_mkt'] = array_key_exists('flag_mkt', $_POST) ? (!empty($_POST['flag_mkt']) ? 1 : 0) : (int)($row['flag_mkt'] ?? 0);
    foreach (['section', 'behavior', 'scope'] as $k) {
        $post[$k] = array_key_exists($k, $_POST) ? (string)$_POST[$k] : (string)($row[$k] ?? '');
    }
    try {
        $id = BudgetArticlesRepository::save($isNew ? null : $id, $post, ['context' => 'agent']);
        $data = ['ok' => true, 'id' => $id, 'item' => BudgetArticlesRepository::find($id)];
    } catch (Throwable $e) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    $p = EventBus::emit('budget.agent.payload', ['op' => 'budget.articles.save', 'params' => ['id' => $id], 'data' => $data]);
    AgentHttp::emit(is_array($p['data'] ?? null) ? $p['data'] : $data);
    return;
}
$data = ['ok' => true, 'is_new' => $isNew, 'item' => $row];
$p = EventBus::emit('budget.agent.payload', ['op' => 'budget.articles.get', 'params' => ['id' => $id], 'data' => $data]);
AgentHttp::emit(is_array($p['data'] ?? null) ? $p['data'] : $data);
