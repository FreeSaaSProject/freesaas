<?php
declare(strict_types=1);

$error = '';
$input = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $input = json_decode(request_raw_body(), true);
    $input = is_array($input) ? $input : $_POST;
    try {
        LlmUsage::save($input);
        if (!AgentHttp::wantsJson()) {
            redirect('/llm/usage?saved=1');
        }
    } catch (InvalidArgumentException $e) {
        $error = $e->getMessage();
        if (AgentHttp::wantsJson()) {
            AgentHttp::error($error);
        }
    }
}

$month = (string)($_GET['month'] ?? '');
if (!preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $month)) {
    $month = date('Y-m');
}
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true] + LlmUsage::overview($month, Auth::userId()));
}
$report = LlmUsage::report($month . '-01', date('Y-m-t', (int)strtotime($month . '-01')));
$prices = LlmUsage::prices();
$external = LlmUsage::externalModels();

// Every model that has a price, needs one or was used this month.
$models = array_unique(array_merge($external, array_keys($prices), array_column($report['model'], 'key')));
$rows = [];
foreach ($models as $m) {
    $rows[] = ['model' => $m, 'external' => in_array($m, $external, true)] + ($prices[$m] ?? []);
}
$limits = LlmUsage::limits();
if ($error !== '') {
    // Keep what was typed.
    foreach ((array)($input['prices'] ?? []) as $r) {
        foreach ($rows as $i => $row) {
            if (is_array($r) && ($r['model'] ?? '') === $row['model']) {
                $rows[$i] = $r + $row;
            }
        }
    }
    $limits = array_intersect_key($input, $limits) + $limits;
}

View::render('usage', [
    'title' => t('llm.usage.title'),
    'message' => !empty($_GET['saved']) ? t('core.common.saved') : '',
    'error' => $error,
    'month' => $month,
    'report' => $report,
    'rows' => $rows,
    'limits' => $limits,
    'spent' => LlmUsage::spent(0),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('llm.menu.usage'), 'current' => true],
    ]),
], 'layout', 'llm');
