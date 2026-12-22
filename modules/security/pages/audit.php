<?php
declare(strict_types=1);

$requested = strtolower(trim((string)($_GET['profile'] ?? '')));
$profiles = SecurityProfiles::all();
if ($requested !== '' && !isset($profiles[$requested])) {
    $requested = '';
}
$audit = SecurityAudit::run($requested === '' ? null : $requested);

$format = strtolower((string)($_GET['format'] ?? ''));
if ($format === 'md' || $format === 'markdown') {
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="security-assessment-' . date('Ymd') . '.md"');
    echo SecurityReport::markdown($audit);

    return;
}

$preview = $audit['profile'] !== SecurityProfiles::DEFAULT ? SecurityProfiles::apply($audit['profile'], true) : null;

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'audit' => $audit,
        'profiles' => array_values(array_map(static fn (array $p): array => ['id' => $p['id'], 'settings' => count($p['settings']), 'extends' => $p['extends']], $profiles)),
        'profile_preview' => $preview,
    ]);

    return;
}

View::render('audit', [
    'title' => t('security.audit.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('security.menu.events'), 'href' => '/security'],
        ['label' => t('security.audit.title'), 'current' => true],
    ]),
    'audit' => $audit,
    'profiles' => $profiles,
    'preview' => $preview,
    'canApply' => Auth::capability('SUPERADMIN_ACCESS'),
], 'layout', 'security');
