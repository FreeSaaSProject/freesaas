<?php
declare(strict_types=1);

require_once base_path('modules/core/lib/UsersRepository.php');
require_once base_path('modules/bots/lib/BotLinksRepository.php');
require_once base_path('modules/bots/lib/BotLinkCodesRepository.php');

$wantsJson = AgentHttp::wantsJson();
$id = (int)(Router::param('id') ?? 0);
$user = $id > 0 ? UsersRepository::find($id) : null;
if ($user === null) {
    if ($wantsJson) {
        AgentHttp::error(t('core.user.err.not_found', ['id' => $id]), 404);
    }
    http_response_code(404);
    View::render('error', [
        'title' => t('core.common.not_found'),
        'message' => t('core.user.err.not_found', ['id' => $id]),
    ]);
    return;
}

try {
    $code = BotLinkCodesRepository::create(BotLinksRepository::SOURCE_STAFF, $id);
    if ($wantsJson) {
        AgentHttp::emit([
            'ok' => true,
            'code' => $code['code'],
            'expires_at' => $code['expires_at'],
            'ttl_seconds' => $code['ttl_seconds'],
        ]);
    }
    flash_set('ok', t('bots.user.link_code_flash', [
        'code' => $code['code'],
        'minutes' => (string)max(1, (int)ceil($code['ttl_seconds'] / 60)),
    ]));
} catch (Throwable $e) {
    if ($wantsJson) {
        AgentHttp::error(t('bots.user.link_code_error'), 400);
    }
    flash_set('error', t('bots.user.link_code_error'));
}
redirect('/users/' . $id);
