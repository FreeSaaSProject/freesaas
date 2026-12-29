<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$rule = NotifyRulesRepository::find($id);
if ($rule === null) {
    if (AgentHttp::wantsJson()) {
        AgentHttp::error(t('notify.err.rule_not_found'), 404);
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('notify.err.rule_not_found'),
    ]);
    return;
}

$rule['name'] = NotifyText::ruleName($rule);
$def = NotifyCatalog::get($rule['event']) ?? [];
$result = null;
$q = trim((string)($_POST['client_q'] ?? ''));
$clientId = (int)($_POST['client_id'] ?? 0);
$userId = (int)($_POST['user_id'] ?? 0);
$found = $q !== '' ? NotifyPick::clients($q) : [];
if ($found !== [] && !isset($found[(string)$clientId])) {
    $clientId = count($found) === 1 ? (int)array_key_first($found) : 0;
}
$ctx = [];
foreach ((array)($def['vars'] ?? []) as $v) {
    $ctx[(string)$v] = trim((string)($_POST['ctx'][$v] ?? '‹' . NotifyText::variable((string)$v) . '›'));
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $facts = $ctx;
    foreach ((array)($_POST['cond'] ?? []) as $k => $v) {
        $facts[(string)$k] = is_array($v) ? $v : trim((string)$v);
    }
    $subjects = $clientId > 0 ? ['client' => ['client_id' => $clientId]] : [];
    if ($userId > 0) {
        foreach (array_diff((array)($def['subjects'] ?? []), ['client']) as $s) {
            $subjects[$s] = ['user_id' => $userId];
        }
    }
    $probe = $rule;
    if (!AgentHttp::wantsJson()) {
        // People check the text and the recipients; limits are listed above and need real facts.
        $probe['conditions'] = [];
        $probe['match'] = [];
    }
    $result = NotifyEngine::testRule($probe, ['ctx' => $facts, 'subjects' => $subjects, 'entity_id' => 0]);
}

if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'rule' => $rule, 'result' => $result, 'def' => $def]);
}

View::render('rule_test', [
    'title' => t('notify.rule.test_title'),
    'rule' => $rule,
    'def' => $def,
    'result' => $result,
    'ctx' => $ctx,
    'user_id' => $userId,
    'client_id' => $clientId,
    'q' => $q,
    'found' => $found,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('notify.menu.rules'), 'href' => '/notify/rules'],
        ['label' => (string)$rule['name'], 'href' => '/notify/rules/' . $id . '/edit'],
        ['label' => t('notify.rules.test'), 'current' => true],
    ]),
], 'layout', 'notify');
