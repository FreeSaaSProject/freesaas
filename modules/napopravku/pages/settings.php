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

    NapopravkuConfig::saveFromInput($body);
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => true, 'config' => NapopravkuConfig::safeSnapshot()]);
    }
    flash('ok', t('napopravku.flash.saved'));
    redirect('/napopravku/settings');
}

$snapshot = NapopravkuConfig::safeSnapshot();
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'config' => $snapshot]);
}

View::render('settings', [
    'title' => t('napopravku.title.settings'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('napopravku.menu.status'), 'href' => '/napopravku'],
        ['label' => t('napopravku.menu.settings'), 'current' => true],
    ]),
    'snapshot' => $snapshot,
], 'layout', 'napopravku');
