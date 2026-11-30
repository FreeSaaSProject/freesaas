<?php
declare(strict_types=1);

/**
 * POST /budget/articles/{id}/delete — delete an article with its plan lines.
 * UI: flash + back to the articles of /budget/settings. JSON: {ok, id, article, usage} or {ok:false, error, usage?, alternative?}.
 * Agents need the platform flag app.agent_allow_delete (like every delete); the director UI does not.
 */
$wantsJson = AgentHttp::wantsJson();
$back = Auth::capability('SUPERADMIN_ACCESS') ? '/budget/settings#articles' : '/budget';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if ($wantsJson) {
        AgentHttp::error(t('core.common.forbidden'), 405);
        return;
    }
    redirect($back);
    return;
}
if ($wantsJson && !AgentHttp::allowsDelete()) {
    AgentHttp::error(t('core.entity.agent_delete_denied'), 403);
    return;
}
$id = (int)(Router::param('id') ?? 0);
$res = BudgetArticlesRepository::tryDelete($id, ['context' => $wantsJson ? 'agent' : 'ui']);
if ($wantsJson) {
    $http = (int)($res['http'] ?? 200);
    unset($res['http']);
    AgentHttp::emit($res, $http);
    return;
}
if (!empty($res['ok'])) {
    $a = (array)($res['article'] ?? []);
    flash_set('ok', t('budget.articles.deleted', ['code' => (string)($a['code'] ?? ''), 'name' => (string)($a['name'] ?? '')]));
} else {
    flash_set('warn', (string)($res['error'] ?? t('core.entity.err.delete_failed')));
}
redirect($back);
