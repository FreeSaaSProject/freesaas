<?php
declare(strict_types=1);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = $_POST;
    if (AgentHttp::wantsJson()) {
        $raw = request_raw_body();
        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $body = array_merge($body, $decoded);
            }
        }
    }

    ProdoctorovConfig::saveFromInput($body);
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => true, 'config' => ProdoctorovConfig::safeSnapshot()]);
    }
    flash('ok', t('prodoctorov.flash.saved'));
    redirect('/prodoctorov/settings');
}

$snapshot = ProdoctorovConfig::safeSnapshot();
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'config' => $snapshot]);
}

View::render('settings', [
    'title' => t('prodoctorov.title.settings'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('prodoctorov.menu.status'), 'href' => '/prodoctorov'],
        ['label' => t('prodoctorov.menu.settings'), 'current' => true],
    ]),
    'snapshot' => $snapshot,
    'widgetHtml' => ProdoctorovConfig::clinicWidgetHtml(),
], 'layout', 'prodoctorov');
