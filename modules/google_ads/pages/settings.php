<?php
declare(strict_types=1);

$json = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $in = $json ? AgentHttp::jsonBody() : $_POST;
    GoogleAdsConfig::save($in);
    if ($json) {
        AgentHttp::emit(['ok' => true, 'config' => GoogleAdsConfig::maskedSummary()]);
    }
    flash_set('ok', t('google_ads.settings.saved'));
    redirect('/google-ads/settings');
}

if ($json) {
    AgentHttp::emit(['ok' => true, 'config' => GoogleAdsConfig::maskedSummary()]);
}

// HTML only (SUPERADMIN_ACCESS page): the snippet embeds the real secret for copy-paste.
View::render('settings', [
    'title' => t('google_ads.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('google_ads.menu.index'), 'href' => '/google-ads'],
        ['label' => t('google_ads.menu.settings'), 'current' => true],
    ]),
    'cfg' => GoogleAdsConfig::maskedSummary(),
    'snippet' => GoogleAdsConfig::scriptSnippet(GoogleAdsConfig::ingestSecret()),
], 'layout', 'google_ads');
