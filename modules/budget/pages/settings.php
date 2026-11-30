<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$error = '';
$message = '';
$rowErrors = [];
$context = $wantsJson ? 'agent' : 'ui';
$agentData = static function (string $op, array $data): array {
    $p = EventBus::emit('budget.agent.payload', ['op' => $op, 'params' => [], 'data' => $data]);
    return is_array($p['data'] ?? null) ? $p['data'] : $data;
};

if ($isPost) {
    try {
        $in = [];
        foreach (array_keys(BudgetSettings::defaults()) as $k) {
            if (!array_key_exists($k, $_POST)) {
                continue;
            }
            $v = $_POST[$k];
            if (is_array($v)) {
                // multi-choice (be_exclude_kinds[]); the form sends an empty first item so «none» can be saved
                $v = implode(',', array_values(array_filter(array_map('strval', $v), static function (string $s): bool {
                    return $s !== '';
                })));
            }
            $in[$k] = $v;
        }
        // Income planning: the form lists every registered metric as «planned» checkboxes; the unchecked ones are the off-list.
        if (!empty($_POST['income_metrics_form']) && !array_key_exists('income_metrics_off', $in)) {
            $planned = array_map('strval', (array)($_POST['income_metrics_on'] ?? []));
            $in['income_metrics_off'] = array_values(array_diff(BudgetIncomeMetrics::knownIds(), $planned));
        }
        BudgetSettings::save($in);

        // Article bindings: only rows that actually changed are written.
        $flags = ['enabled', 'flag_mkt'];
        foreach ((array)($_POST['art'] ?? []) as $aid => $post) {
            if (!is_array($post)) {
                continue;
            }
            $aid = (int)$aid;
            foreach ($flags as $f) {
                $post[$f] = !empty($post[$f]) ? 1 : 0;
            }
            if ($aid < 1) {
                if (trim((string)($post['code'] ?? '')) === '' && trim((string)($post['name'] ?? '')) === '') {
                    continue;
                }
                $post['enabled'] = 1;
            } else {
                $cur = BudgetArticlesRepository::find($aid);
                if ($cur === null) {
                    continue;
                }
                // Keys the row does not carry (extension fields of budget.article.fields) always count as a change.
                $same = true;
                foreach ($post as $f => $val) {
                    if (!array_key_exists($f, $cur) || (string)$val !== (string)$cur[$f]) {
                        $same = false;
                        break;
                    }
                }
                if ($same) {
                    continue;
                }
            }
            try {
                BudgetArticlesRepository::save($aid > 0 ? $aid : null, $post, ['context' => $context]);
            } catch (Throwable $e) {
                $rowErrors[$aid] = $e->getMessage();
            }
        }

        $ext = EventBus::emit('budget.settings.save', ['post' => $_POST, 'context' => $context, 'error' => '']);
        if (trim((string)($ext['error'] ?? '')) !== '') {
            $rowErrors[-1] = (string)$ext['error'];
        }
        if ($rowErrors !== []) {
            throw new RuntimeException(implode('; ', array_unique($rowErrors)));
        }
        if ($wantsJson) {
            AgentHttp::emit($agentData('budget.settings.save', [
                'ok' => true,
                'settings' => BudgetSettings::values(),
                'income_metrics' => BudgetIncomeMetrics::describe(true),
                'articles' => BudgetArticlesRepository::listAll(false),
            ]));
            return;
        }
        flash_set('ok', t('budget.settings.saved'));
        redirect('/budget/settings');
    } catch (Throwable $e) {
        $error = $e->getMessage();
        if ($wantsJson) {
            AgentHttp::error($error, 400);
            return;
        }
    }
}

$sections = EventBus::emit('budget.settings.sections', ['html' => [], 'data' => [], 'context' => $context]);
if ($wantsJson) {
    AgentHttp::emit($agentData('budget.settings.get', [
        'ok' => true,
        'settings' => BudgetSettings::values(),
        'defaults' => BudgetSettings::defaults(),
        'income_metrics' => BudgetIncomeMetrics::describe(true),
        'articles' => BudgetArticlesRepository::listAll(false),
        'extra' => is_array($sections['data'] ?? null) ? $sections['data'] : [],
    ]));
    return;
}
$flash = flash_take();
if ($flash !== null && (string)$flash['type'] === 'ok') {
    $message = (string)$flash['message'];
}
View::render('settings', [
    'title' => t('budget.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('budget.settings.title'), 'current' => true],
    ]),
    'values' => BudgetSettings::values(),
    'articles' => BudgetArticlesRepository::listAll(false),
    'typeNames' => class_exists('AccountMoveTypesRepository') ? AccountMoveTypesRepository::names(true) : [],
    'extraHtml' => array_values(array_filter((array)($sections['html'] ?? []), 'is_string')),
    'branchActive' => BudgetBranch::isActive(),
    'rowErrors' => $rowErrors,
    'message' => $message,
    'error' => $error,
], 'layout', 'budget');
