<?php
declare(strict_types=1);

$message = '';
$error = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? 'save');
    try {
        if ($action === 'subscribe_webhook') {
            if (class_exists('Csrf', false) && !AgentHttp::wantsJson() && !Csrf::verify()) {
                Csrf::deny('csrf');
            }
            // `audience` here is a BotRegistry code: legacy staff|client or a dedicated bot.
            $audience = strtolower(trim((string)($_POST['code'] ?? $_POST['audience'] ?? '')));
            $platform = strtolower(trim((string)($_POST['platform'] ?? '')));
            if (BotRegistry::channel($audience, $platform) === null) {
                throw new InvalidArgumentException(t('bots.settings.subscribe_bad_args'));
            }
            $origin = '';
            if (class_exists('AgentOps', false)) {
                $origin = AgentOps::publicOrigin();
            }
            if ($origin === '') {
                $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
                $host = (string)($_SERVER['HTTP_HOST'] ?? '');
                $origin = ($https ? 'https://' : 'http://') . $host;
            }
            $url = rtrim($origin, '/') . '/bots/webhook/' . $platform . '/' . $audience;
            $res = BotClient::subscribeWebhook($audience, $platform, $url);
            if (empty($res['ok'])) {
                throw new RuntimeException((string)($res['error'] ?? t('bots.settings.subscribe_fail')));
            }
            $extra = '';
            if (!empty($res['ip_address'])) {
                $extra = ' · IP ' . (string)$res['ip_address'];
            }
            $label = BotRegistry::isLegacyCode($audience) ? t('bots.settings.audience.' . $audience) : $audience;
            $message = t('bots.settings.subscribe_ok', [
                'channel' => $label . ' / ' . t('bots.settings.platform.' . $platform),
                'url' => $url,
            ]) . $extra;
        } elseif ($action === 'bot_save' || $action === 'bot_delete') {
            if (class_exists('Csrf', false) && !AgentHttp::wantsJson() && !Csrf::verify()) {
                Csrf::deny('csrf');
            }
            $botCode = strtolower(trim((string)($_POST['code'] ?? '')));
            $botPlatform = strtolower(trim((string)($_POST['platform'] ?? '')));
            if ($action === 'bot_delete') {
                BotRegistry::delete($botCode, $botPlatform);
                $message = t('bots.registry.deleted');
            } else {
                $purposes = $_POST['purposes'] ?? '';
                BotRegistry::save($botCode, $botPlatform, [
                    'audience' => (string)($_POST['audience'] ?? 'staff'),
                    'title' => (string)($_POST['title'] ?? ''),
                    'token' => (string)($_POST['token'] ?? ''),
                    'webhook_secret' => (string)($_POST['webhook_secret'] ?? ''),
                    'purposes' => is_array($purposes) ? $purposes : (string)$purposes,
                ]);
                $message = t('bots.registry.saved');
            }
        } else {
            BotsConfig::saveFromPost($_POST);
            $message = t('core.common.saved');
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$channels = BotsConfig::listForUi();
$registryBots = array_values(array_filter(BotRegistry::listForUi(), static fn (array $b): bool => empty($b['legacy'])));
$purposeCatalog = BotRegistry::purposeCatalog();
$maxSsl = BotsConfig::maxSslInsecure();
$telegramWebhooks = [
    'staff' => BotClient::telegramGetWebhookInfo('staff'),
    'client' => BotClient::telegramGetWebhookInfo('client'),
];
$telegramMe = [
    'staff' => BotClient::telegramGetMe('staff'),
    'client' => BotClient::telegramGetMe('client'),
];

if (AgentHttp::wantsJson()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $error !== '') {
        AgentHttp::error($error, 400);
    }
    AgentHttp::emit([
        'ok' => true,
        'message' => $message,
        'max_ssl_insecure' => $maxSsl,
        'channels' => $channels,
        'bots' => $registryBots,
        'purposes' => array_keys($purposeCatalog),
        'client_telegram_username' => BotsConfig::clientTelegramUsername(),
        'client_max_bot_url' => BotsConfig::clientMaxBotUrl(),
        'telegram_webhooks' => $telegramWebhooks,
        'telegram_me' => $telegramMe,
    ]);
}

View::render('settings', [
    'title' => t('bots.settings.title'),
    'message' => $message,
    'error' => $error,
    'channels' => $channels,
    'registryBots' => $registryBots,
    'purposeCatalog' => $purposeCatalog,
    'maxSsl' => $maxSsl,
    'clientTelegramUsername' => BotsConfig::clientTelegramUsername(),
    'clientMaxBotUrl' => BotsConfig::clientMaxBotUrl(),
    'telegramWebhooks' => $telegramWebhooks,
    'telegramMe' => $telegramMe,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('bots.menu.settings'), 'current' => true],
    ]),
], 'layout', 'bots');
