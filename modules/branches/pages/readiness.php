<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (class_exists('Csrf', false) && !Csrf::verify()) {
        Csrf::deny('csrf');
        return;
    }
    $action = trim((string)($_POST['action'] ?? ''));
    try {
        if ($action === 'job_start') {
            $rawScopes = $_POST['scopes'] ?? [];
            $job = LongJob::start(BranchesReadinessJob::TYPE, [
                'target_branch_id' => (int)($_POST['target_branch_id'] ?? 0),
                'scopes' => is_array($rawScopes) ? array_values(array_map('strval', $rawScopes)) : [],
                'by_staff' => !empty($_POST['by_staff']),
                'dry_run' => !empty($_POST['dry_run']),
            ], ['context' => 'ui']);
            AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
        }
        if ($action === 'job_tick') {
            $job = LongJob::tick((string)($_POST['job_id'] ?? ''), BranchesReadinessJob::TYPE);
            $failed = ($job['status'] ?? '') === LongJob::STATUS_ERROR;
            AgentHttp::emit([
                'ok' => !$failed,
                'job' => LongJob::public($job),
                'error' => $failed ? (string)($job['error'] ?? $job['message'] ?? '') : null,
            ]);
        }
        if ($action === 'job_cancel') {
            $job = LongJob::cancel((string)($_POST['job_id'] ?? ''), BranchesReadinessJob::TYPE);
            AgentHttp::emit(['ok' => true, 'job' => LongJob::public($job)]);
        }
        AgentHttp::error('Unknown action', 400);
    } catch (Throwable $e) {
        AgentHttp::error($e->getMessage(), 400);
    }
    return;
}

$branches = BranchesRepository::all(true);
$report = BranchesReadiness::report();
$target = (int)($_GET['target_branch_id'] ?? 0);
if ($target < 1) {
    $target = (int)($branches[0]['id'] ?? 0);
}
$selected = [];
foreach ($report as $r) {
    if ($r['required'] && $r['unassigned'] > 0) {
        $selected[] = $r['key'];
    }
}
$operators = BranchesReadiness::operatorsWithoutBranches();

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'ready' => BranchesReadiness::requiredUnassignedCount() === 0,
        'scopes' => $report,
        'operators_without_branches' => $operators,
        'branches' => array_map(static fn (array $b): array => ['id' => (int)$b['id'], 'name' => (string)$b['name']], $branches),
    ]);
    return;
}

View::render('readiness', [
    'title' => t('branches.ready.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('branches.menu.list'), 'href' => '/branches'],
        ['label' => t('branches.ready.title'), 'current' => true],
    ]),
    'report' => $report,
    'branches' => $branches,
    'target' => $target,
    'selected' => $selected,
    'byStaff' => true,
    'autostart' => !empty($_GET['autostart']),
    'operators' => $operators,
], 'layout', 'branches');
