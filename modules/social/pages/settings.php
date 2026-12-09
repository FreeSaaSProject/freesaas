<?php
declare(strict_types=1);

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Config::set('social', 'storage_root', trim((string)($_POST['storage_root'] ?? 'var/social')));
    Config::set('social', 'public_base_url', trim((string)($_POST['public_base_url'] ?? '')));
    Config::set('social', 'meta_app_id', trim((string)($_POST['meta_app_id'] ?? '')));
    $secret = trim((string)($_POST['meta_app_secret'] ?? ''));
    if ($secret !== '' && $secret !== '********') {
        Config::set('social', 'meta_app_secret', $secret);
    }
    $token = trim((string)($_POST['meta_access_token'] ?? ''));
    if ($token !== '' && $token !== '********') {
        Config::set('social', 'meta_access_token', $token);
    }
    if ($wantsJson) {
        $meta = SocialConfig::meta();
        AgentHttp::emit([
            'ok' => true,
            'storage_root' => (string)Config::get('social', 'storage_root', 'var/social'),
            'public_base_url' => SocialConfig::publicBaseUrl(),
            'meta_app_id' => $meta['app_id'],
            'meta_app_secret_set' => $meta['app_secret'] !== '',
            'meta_access_token_set' => $meta['access_token'] !== '',
        ]);
    }
    flash('ok', t('social.flash.saved'));
    redirect('/social/settings');
}

$meta = SocialConfig::meta();
if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'storage_root' => (string)Config::get('social', 'storage_root', 'var/social'),
        'public_base_url' => SocialConfig::publicBaseUrl(),
        'meta_app_id' => $meta['app_id'],
        'meta_app_secret_set' => $meta['app_secret'] !== '',
        'meta_access_token_set' => $meta['access_token'] !== '',
    ]);
}
View::render('settings', [
    'title' => t('social.settings.title'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.settings'), 'current' => true],
    ]),
    'storage_root' => (string)Config::get('social', 'storage_root', 'var/social'),
    'public_base_url' => SocialConfig::publicBaseUrl(),
    'meta_app_id' => $meta['app_id'],
    'meta_app_secret_set' => $meta['app_secret'] !== '',
    'meta_access_token_set' => $meta['access_token'] !== '',
], 'layout', 'social');
