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

    SberzdorovyeConfig::saveFromInput($body);
    if (AgentHttp::wantsJson()) {
        AgentHttp::emit(['ok' => true, 'config' => SberzdorovyeConfig::safeSnapshot()]);
    }
    flash('ok', t('sberzdorovye.flash.saved'));
    redirect('/sberzdorovye/settings');
}

$snapshot = SberzdorovyeConfig::safeSnapshot();
if (AgentHttp::wantsJson()) {
    AgentHttp::emit(['ok' => true, 'config' => $snapshot]);
}

View::render('settings', [
    'title' => t('sberzdorovye.title.settings'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('sberzdorovye.menu.status'), 'href' => '/sberzdorovye'],
        ['label' => t('sberzdorovye.menu.settings'), 'current' => true],
    ]),
    'snapshot' => $snapshot,
], 'layout', 'sberzdorovye');
