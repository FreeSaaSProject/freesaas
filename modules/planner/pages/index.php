<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$in = $isPost ? $_POST : $_GET;
if ($isPost && $in === []) {
    $body = json_decode(request_raw_body(), true);
    $in = is_array($body) ? $body : [];
}
$canEdit = Auth::can('planner.edit');
$branchActive = BudgetBranch::isActive();
$branchId = BudgetBranch::requestId();
if ($branchId === BudgetBranch::ALL) {
    $branchId = 0;
}
$ym = isset($in['ym']) && preg_match('/^\d{4}-\d{2}$/', (string)$in['ym']) ? (string)$in['ym'] : BudgetPlan::nextMonth();
$kind = (string)($in['base'] ?? 'r12');
if (!in_array($kind, PlannerBaseline::KINDS, true)) {
    $kind = 'r12';
}
$profile = (string)($in['profile'] ?? '');
$manual = [];
foreach (['leads', 'ads', 'clients_new', 'clients_repeat', 'clients_rebook', 'visits', 'services', 'programs', 'cash'] as $mk) {
    if (isset($in['manual'][$mk]) && is_numeric(str_replace(',', '.', (string)$in['manual'][$mk]))) {
        $manual[$mk] = (float)str_replace(',', '.', (string)$in['manual'][$mk]);
    }
}
$action = (string)($in['action'] ?? '');
$rebuild = $action === 'reset' || !empty($in['rebuild']);

$readState = static function (array $in): ?array {
    if (isset($in['state']) && is_string($in['state'])) {
        $decoded = json_decode($in['state'], true);
        return is_array($decoded) ? $decoded : null;
    }
    return is_array($in['state'] ?? null) ? $in['state'] : null;
};

try {
    if ($isPost && in_array($action, ['save', 'reset', 'solve', 'apply', 'preview'], true) && !$canEdit && $action !== 'preview') {
        throw new RuntimeException(t('planner.err.edit'));
    }
    if ($isPost && $action === 'preview' && !$canEdit) {
        throw new RuntimeException(t('planner.err.edit'));
    }
    $screen = PlannerScreen::load($ym, $branchId, $kind, $profile, $manual, $rebuild || $action === 'reset');
    $posted = $readState($in);
    if ($posted !== null) {
        $screen['state'] = PlannerScreen::normalizeState($screen['base'], $posted);
        foreach (['pess', 'base', 'opt'] as $name) {
            $screen['results'][$name] = PlannerModel::evaluate($screen['base'], $screen['state']['scenarios'][$name]);
        }
    }
    $active = (string)($screen['state']['active'] ?? 'base');
    if (isset($in['scenario']) && in_array((string)$in['scenario'], ['pess', 'base', 'opt'], true)) {
        $active = (string)$in['scenario'];
        $screen['state']['active'] = $active;
    }

    if ($isPost && $action === 'solve') {
        $row = (string)($in['row'] ?? '');
        $value = (float)str_replace([',', ' '], ['.', ''], (string)($in['value'] ?? '0'));
        $moved = PlannerModel::drag($screen['base'], $screen['state']['scenarios'][$active], $row, $value);
        $screen['state']['scenarios'][$active] = $moved['scenario'];
        $screen['results'][$active] = $moved['result'];
        $screen['note'] = $moved['note'];
        $screen['ok'] = $moved['ok'];
    }
    if ($isPost && $action === 'save') {
        if (!$canEdit) {
            throw new RuntimeException(t('planner.err.edit'));
        }
        PlannerStore::save($ym, $branchId, (string)$screen['base']['profile'], (string)$screen['base']['base_kind'], $screen['base'], $screen['state'], Auth::userId());
        if (!$wantsJson) {
            flash_set('ok', t('planner.saved'));
            redirect('/planner?ym=' . rawurlencode($ym) . ($branchActive ? '&branch=' . $branchId : '') . '&base=' . rawurlencode($kind));
        }
    }
    if ($isPost && $action === 'reset') {
        if (!$canEdit) {
            throw new RuntimeException(t('planner.err.edit'));
        }
        PlannerStore::save($ym, $branchId, (string)$screen['base']['profile'], (string)$screen['base']['base_kind'], $screen['base'], $screen['state'], Auth::userId());
        if (!$wantsJson) {
            flash_set('ok', t('planner.reset_done'));
            redirect('/planner?ym=' . rawurlencode($ym) . ($branchActive ? '&branch=' . $branchId : '') . '&base=' . rawurlencode($kind) . '&rebuild=1');
        }
    }

    $preview = null;
    $months = PlannerScreen::monthsFromRequest($in, $ym);
    if ($isPost && ($action === 'preview' || $action === 'apply')) {
        $preview = PlannerApply::preview($screen['base'], $screen['state']['scenarios'][$active], $months, $branchId);
    }
    if ($isPost && $action === 'apply') {
        $done = PlannerApply::apply(
            $screen['base'],
            $screen['state']['scenarios'][$active],
            $months,
            $branchId,
            !empty($in['confirm']),
            $active === 'base' ? '' : $active
        );
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'applied' => $done, 'preview' => $preview]);
            return;
        }
        flash_set('ok', t('planner.applied', ['months' => implode(', ', $done['written'])]));
        redirect('/budget?ym=' . rawurlencode($months[0]) . '&mode=month' . ($branchActive ? '&branch=' . $branchId : ''));
    }
} catch (Throwable $e) {
    if ($wantsJson) {
        AgentHttp::error($e->getMessage(), 400);
        return;
    }
    $error = $e->getMessage();
    $screen = $screen ?? PlannerScreen::load($ym, $branchId, $kind, $profile, $manual, true);
    $preview = $preview ?? null;
    $active = (string)($screen['state']['active'] ?? 'base');
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'ym' => $ym,
        'branch_id' => $branchId,
        'base' => $screen['base'],
        'state' => $screen['state'],
        'results' => $screen['results'],
        'saved' => !empty($screen['saved']),
        'note' => (string)($screen['note'] ?? ''),
        'preview' => $preview,
        'can_edit' => $canEdit,
        'can_apply' => $canEdit && Auth::can('budget.edit'),
    ]);
    return;
}

View::render('index', [
    'title' => t('planner.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('planner.title'), 'current' => true],
    ]),
    'flash' => flash_take(),
    'error' => isset($error) ? (string)$error : '',
    'ym' => $ym,
    'kind' => $kind,
    'profile' => (string)$screen['base']['profile'],
    'branchId' => $branchId,
    'branchActive' => $branchActive,
    'branchOptions' => BudgetBranch::options(),
    'canEdit' => $canEdit,
    'canApply' => $canEdit && Auth::can('budget.edit'),
    'screen' => $screen,
    'preview' => $preview,
    'active' => $active ?? 'base',
], 'layout', 'planner');
