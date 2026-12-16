<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$cfg = DocsTochkaConfig::public();
$auth = DocsTochkaPush::resolveAuth();
$issues = [];
if ($cfg['customer_code'] === '') {
    $issues[] = t('docs_tochka.status.issue_customer');
}
if ($cfg['account_id'] === '') {
    $issues[] = t('docs_tochka.status.issue_account');
}
if (!$auth['ok']) {
    $issues[] = (string)($auth['error'] ?? t('docs_tochka.err.connection'));
}
if (!DocsTochkaInvoicesRepository::ready()) {
    $issues[] = t('docs_tochka.status.issue_table');
}
if (!ModuleManager::isEnabled('docs')) {
    $issues[] = t('docs_tochka.status.issue_docs');
}
if (!ModuleManager::isEnabled('banks_tochka')) {
    $issues[] = t('docs_tochka.status.issue_banks_tochka');
}

$payload = [
    'ok' => $issues === [],
    'settings' => $cfg,
    'auth_ok' => !empty($auth['ok']),
    'connection_id' => (int)($auth['connection_id'] ?? 0),
    'table_ready' => DocsTochkaInvoicesRepository::ready(),
    'issues' => $issues,
    'notes' => [
        t('docs_tochka.status.note_mcp'),
        t('docs_tochka.status.note_edo'),
        t('docs_tochka.status.note_scope'),
    ],
];

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('docs_tochka.menu.status'),
    'payload' => $payload,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('docs_tochka.menu.status'), 'current' => true],
    ]),
], 'layout', 'docs_tochka');
