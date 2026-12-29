<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$payload = DocsTochkaSetup::snapshot();
$invoices = DocsTochkaInvoicesRepository::recent();
$closing = DocsTochkaClosingRepository::recent();
$payload['invoices'] = $invoices;
$payload['closing'] = $closing;
$journal = [];
foreach ($invoices as $r) {
    $journal[] = $r + ['kind' => 'invoice'];
}
foreach ($closing as $r) {
    $journal[] = $r + ['status' => 'created', 'last_error' => ''];
}
usort($journal, static fn(array $a, array $b): int => (int)$b['dt_update'] <=> (int)$a['dt_update']);

if ($wantsJson) {
    AgentHttp::emit($payload);
    return;
}

View::render('status', [
    'title' => t('docs_tochka.menu.status'),
    'payload' => $payload,
    'journal' => $journal,
    'canManage' => DocsTochkaSetup::canManage(),
    'flash' => flash_take(),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('docs.menu.group'), 'href' => '/documents'],
        ['label' => t('docs_tochka.menu.status'), 'current' => true],
    ]),
], 'layout', 'docs_tochka');
