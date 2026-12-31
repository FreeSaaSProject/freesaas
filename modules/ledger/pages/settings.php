<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();
$error = '';
$usage = LedgerSettings::usage();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        LedgerSettings::save($wantsJson ? AgentOps::requestInput() : $_POST);
        if ($wantsJson) {
            AgentHttp::emit([
                'ok' => true,
                'settings' => LedgerSettings::values(),
                'usage' => LedgerSettings::usage(),
            ]);
            return;
        }
        flash_set('ok', t('core.common.saved'));
        redirect('/ledger/settings');
        return;
    } catch (Throwable $e) {
        AgentHttp::rethrowIfCapture($e);
        if ($wantsJson) {
            AgentHttp::error($e->getMessage(), 400);
            return;
        }
        $error = $e->getMessage();
        $usage = LedgerSettings::usage();
    }
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'settings' => LedgerSettings::values(),
        'usage' => $usage,
    ]);
    return;
}

View::render('settings', [
    'title' => t('ledger.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('ledger.menu.moves'), 'href' => '/ledger/moves'],
        ['label' => t('ledger.menu.settings'), 'current' => true],
    ]),
    'values' => LedgerSettings::values(),
    'usage' => $usage,
    'error' => $error,
], 'layout', 'ledger');
