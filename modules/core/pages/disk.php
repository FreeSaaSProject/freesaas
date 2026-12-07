<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if (!Auth::capability('SUPERADMIN_ACCESS')) {
    if ($wantsJson) {
        AgentHttp::error(t('core.disk.err.superadmin'), 403);
        return;
    }
    http_response_code(403);
    echo t('core.disk.err.superadmin');
    return;
}

$report = DiskUsage::snapshot();

if ($wantsJson) {
    AgentHttp::emit(array_merge(['ok' => true], $report));
    return;
}

$deepRoots = [];
foreach (($report['entries'] ?? []) as $row) {
    if (!is_array($row) || empty($row['is_dir']) || empty($row['exists'])) {
        continue;
    }
    $p = (string)($row['path'] ?? '');
    if ($p === '' || $p === '.') {
        continue;
    }
    $deepRoots[] = $p;
}
if (!in_array('var', $deepRoots, true) && is_dir(base_path('var'))) {
    array_unshift($deepRoots, 'var');
}

View::render('disk', [
    'title' => t('core.disk.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('core.disk.title'), 'current' => true],
    ]),
    'report' => $report,
    'deep_roots' => $deepRoots,
], 'layout', 'core');
