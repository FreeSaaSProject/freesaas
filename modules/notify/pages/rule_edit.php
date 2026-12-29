<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$error = '';
$wantsJson = AgentHttp::wantsJson();

$rule = $id > 0 ? NotifyRulesRepository::find($id) : NotifyRuleForm::blank();
if ($rule === null) {
    if ($wantsJson) {
        AgentHttp::error(t('notify.err.rule_not_found'), 404);
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('notify.err.rule_not_found'),
    ]);
    return;
}
if ($id > 0) {
    $rule['name'] = NotifyText::ruleName($rule);
}

$json = (string)($_GET['view'] ?? '') === 'json';
$jsonText = '';
if ($isPost) {
    try {
        $input = NotifyRuleForm::fromPost($_POST, $rule);
        if (!empty($_POST['form']) && isset($_POST['refresh'])) {
            // The screen asks for the fields that belong to the new choice; nothing is saved.
            $rule = array_merge($rule, NotifyRuleForm::step($input, (string)$_POST['refresh']));
        } else {
            $rule = array_merge($rule, $input);
            $problem = NotifyRuleForm::missing($input);
            if ($problem !== '') {
                throw new InvalidArgumentException($problem);
            }
            if (!empty($_POST['form'])) {
                $input['conditions'] = NotifyRuleForm::filled($input['conditions']);
            }
            if (trim((string)$input['name']) === '') {
                $input['name'] = NotifyText::autoName($input);
            }
            $savedId = NotifyRulesRepository::save($id, $input);
            if ($wantsJson) {
                AgentHttp::emit(['ok' => true, 'id' => $savedId, 'rule' => NotifyRulesRepository::find($savedId)]);
            }
            redirect('/notify/rules');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
        }
        $jsonText = (string)($_POST['recipe_json'] ?? '');
    }
} elseif ($id < 1 && !$json) {
    $def = NotifyCatalog::get(trim((string)($_GET['event'] ?? '')));
    if ($def !== null) {
        $rule = NotifyRuleForm::forEvent($rule, $def);
    }
}

$def = (string)$rule['event'] !== '' ? NotifyCatalog::get((string)$rule['event']) : null;

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'rule' => $rule,
        'summary' => NotifyText::describe($rule),
        'recipe' => NotifyRecipes::fromRule($rule),
        'event_def' => $def,
        'events' => NotifyCatalog::labels(),
    ]);
}

$title = $id > 0 ? t('notify.rule.edit_title') : t('notify.rule.new_title');
$crumbs = Breadcrumbs::withHome([
    ['label' => t('notify.menu.rules'), 'href' => '/notify/rules'],
    ['label' => $id > 0 ? (string)$rule['name'] : t('notify.rules.new'), 'current' => true],
]);

if ($json) {
    View::render('rule_json', [
        'title' => $title,
        'rule' => $rule,
        'json' => $jsonText !== '' ? $jsonText : (string)json_encode(
            NotifyRecipes::fromRule($rule),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        ),
        'error' => $error,
        'breadcrumbs' => $crumbs,
    ], 'layout', 'notify');
    return;
}

View::render('rule_edit', [
    'title' => $title,
    'rule' => $rule,
    'def' => $def,
    'events' => NotifyCatalog::grouped(),
    'templates' => NotifyTemplatesRepository::names(false),
    'error' => $error,
    'breadcrumbs' => $crumbs,
], 'layout', 'notify');
