<?php
declare(strict_types=1);

$id = (int)(Router::param('id') ?? 0);
$isNew = $id < 1;
$row = $isNew ? null : SocialChannelsRepository::find($id);
if (!$isNew && $row === null) {
    http_response_code(404);
    echo t('social.err.not_found');
    return;
}

$wantsJson = AgentHttp::wantsJson();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $settingsRaw = trim((string)($_POST['settings_json'] ?? ''));
    $settings = [];
    if ($settingsRaw !== '') {
        $decoded = json_decode($settingsRaw, true);
        if (!is_array($decoded)) {
            if ($wantsJson) {
                AgentHttp::error('Invalid settings JSON', 400);
            }
            flash('error', 'Invalid settings JSON');
            redirect(request_path());
        }
        $settings = $decoded;
    }
    $secrets = [];
    foreach (['bot_code', 'telegram_token', 'max_token', 'meta_token'] as $sk) {
        if (isset($_POST['secret_' . $sk]) && trim((string)$_POST['secret_' . $sk]) !== '') {
            $secrets[$sk] = trim((string)$_POST['secret_' . $sk]);
        }
    }
    $data = [
        'driver' => (string)($_POST['driver'] ?? 'manual'),
        'name' => (string)($_POST['name'] ?? ''),
        'locale' => (string)($_POST['locale'] ?? ''),
        'enabled' => !empty($_POST['enabled']),
        'approval_mode' => (string)($_POST['approval_mode'] ?? 'manual_place'),
        'settings' => $settings,
        'policy_override' => (string)($_POST['policy_override'] ?? ''),
        'num' => (int)($_POST['num'] ?? 0),
        'secrets' => $secrets,
    ];
    if ($isNew) {
        $id = SocialChannelsRepository::create($data);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'id' => $id, 'channel' => SocialChannelsRepository::publicDto(SocialChannelsRepository::find($id))]);
        }
        flash('ok', t('social.flash.created'));
    } else {
        SocialChannelsRepository::update($id, $data);
        if ($wantsJson) {
            AgentHttp::emit(['ok' => true, 'channel' => SocialChannelsRepository::publicDto(SocialChannelsRepository::find($id))]);
        }
        flash('ok', t('social.flash.saved'));
    }
    redirect('/social/channels');
}

if ($wantsJson) {
    AgentHttp::emit([
        'ok' => true,
        'is_new' => $isNew,
        'channel' => SocialChannelsRepository::publicDto($row),
    ]);
}

View::render('channel_edit', [
    'title' => $isNew ? t('social.channels.new') : (string)($row['name'] ?? ''),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('social.menu.channels'), 'href' => '/social/channels'],
        ['label' => $isNew ? t('social.channels.new') : (string)($row['name'] ?? ''), 'current' => true],
    ]),
    'row' => $row,
    'is_new' => $isNew,
    'secrets_configured' => !$isNew && SocialConfig::channelSecretsConfigured($id),
], 'layout', 'social');
