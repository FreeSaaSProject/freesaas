<?php
declare(strict_types=1);

$message = '';
$error = '';
/** @var array<string,mixed>|null $testResult last connection/send probe (secrets already scrubbed) */
$testResult = null;

$webhookOrigin = static function (): string {
    $origin = '';
    if (class_exists('AgentOps', false)) {
        $origin = AgentOps::publicOrigin();
    }
    if ($origin === '') {
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        $origin = ($https ? 'https://' : 'http://') . $host;
    }
    return rtrim($origin, '/');
};

$botLabel = static function (string $code, string $platform): string {
    $name = BotRegistry::isLegacyCode($code) ? t('bots.settings.audience.' . $code) : $code;
    return $name . ' / ' . t('bots.settings.platform.' . $platform);
};

/** Probe the bot token (Max GET /me + /subscriptions, Telegram getMe + getWebhookInfo) into a UI/JSON result. */
$probeConnection = static function (string $code, string $platform) use ($webhookOrigin, $botLabel): array {
    $label = $botLabel($code, $platform);
    $probe = BotClient::testConnection($code, $platform, $webhookOrigin() . BotRegistry::webhookPath($code, $platform));
    $lines = [];
    if ($probe['ok']) {
        $me = (array)$probe['me'];
        $who = trim((string)($me['name'] ?? $me['first_name'] ?? ''));
        $username = ltrim(trim((string)($me['username'] ?? '')), '@');
        $lines[] = t('bots.test.conn_ok', [
            'bot' => $who !== '' ? $who : $label,
            'username' => $username !== '' ? '@' . $username : '—',
        ]);
        $wh = (array)$probe['webhook'];
        if (empty($wh['ok'])) {
            $lines[] = t('bots.test.webhook_unknown', ['error' => (string)($wh['error'] ?? '')]);
        } elseif ((array)$wh['urls'] === []) {
            $lines[] = t('bots.test.webhook_none');
        } elseif ($probe['webhook_match'] === true) {
            $lines[] = t('bots.test.webhook_ok', ['url' => (string)$probe['expected_webhook']]);
        } else {
            $lines[] = t('bots.test.webhook_mismatch', [
                'url' => implode(', ', (array)$wh['urls']),
                'expected' => (string)$probe['expected_webhook'],
            ]);
        }
        if ((string)($wh['last_error'] ?? '') !== '') {
            $lines[] = t('bots.test.webhook_last_error', ['error' => (string)$wh['last_error']]);
        }
    } else {
        $lines[] = t('bots.test.conn_fail', ['error' => (string)$probe['error']]);
    }
    return ['kind' => 'connection', 'title' => $label, 'ok' => (bool)$probe['ok'], 'lines' => $lines, 'response' => $probe];
};

// Tabs: channels (staff/client), dedicated (registry bots), extra (public links + options).
$tabs = ['channels', 'dedicated', 'extra'];
$tab = strtolower(trim((string)($_POST['tab'] ?? $_GET['tab'] ?? '')));
if (!in_array($tab, $tabs, true)) {
    $postCode = strtolower(trim((string)($_POST['code'] ?? $_POST['audience'] ?? '')));
    $postAction = (string)($_POST['action'] ?? '');
    $tab = (strpos($postAction, 'bot_') === 0 || ($postCode !== '' && !BotRegistry::isLegacyCode($postCode))) ? 'dedicated' : 'channels';
}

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
            $url = $webhookOrigin() . '/bots/webhook/' . $platform . '/' . $audience;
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
        } elseif ($action === 'test_connection' || $action === 'test_send') {
            if (class_exists('Csrf', false) && !AgentHttp::wantsJson() && !Csrf::verify()) {
                Csrf::deny('csrf');
            }
            // Same bot addressing as subscribe_webhook: legacy staff|client or a dedicated registry code.
            $tCode = strtolower(trim((string)($_POST['code'] ?? $_POST['audience'] ?? '')));
            $tPlatform = strtolower(trim((string)($_POST['platform'] ?? '')));
            if (BotRegistry::channel($tCode, $tPlatform) === null) {
                throw new InvalidArgumentException(t('bots.settings.subscribe_bad_args'));
            }
            if ($action === 'test_connection') {
                $testResult = $probeConnection($tCode, $tPlatform);
            } else {
                $targets = BotLinksRepository::tableReady()
                    ? BotLinksRepository::targets(BotLinksRepository::SOURCE_STAFF, (int)Auth::userId())
                    : ['telegram' => '', 'max' => ''];
                $chatId = (string)($targets[$tPlatform] ?? '');
                if ($chatId === '') {
                    throw new InvalidArgumentException(t('bots.test.not_linked', ['platform' => t('bots.settings.platform.' . $tPlatform)]));
                }
                $label = $botLabel($tCode, $tPlatform);
                $sent = BotClient::testSend($tCode, $tPlatform, $chatId, t('bots.test.send_text', ['bot' => $label]));
                $testResult = [
                    'kind' => 'send',
                    'title' => $label,
                    'ok' => (bool)$sent['ok'],
                    'lines' => [$sent['ok'] ? t('bots.test.send_ok', ['chat' => $chatId]) : t('bots.test.send_fail', ['error' => (string)$sent['error']])],
                    'response' => $sent,
                ];
            }
            if ($testResult['ok']) {
                $message = (string)$testResult['lines'][0];
            } else {
                $error = (string)$testResult['lines'][0];
            }
        } elseif ($action === 'bot_token') {
            if (class_exists('Csrf', false) && !AgentHttp::wantsJson() && !Csrf::verify()) {
                Csrf::deny('csrf');
            }
            $botCode = strtolower(trim((string)($_POST['code'] ?? '')));
            $botPlatform = strtolower(trim((string)($_POST['platform'] ?? '')));
            $newToken = trim((string)($_POST['token'] ?? ''));
            if (BotRegistry::isLegacyCode($botCode) || BotRegistry::channel($botCode, $botPlatform) === null) {
                throw new InvalidArgumentException(t('bots.settings.subscribe_bad_args'));
            }
            BotRegistry::save($botCode, $botPlatform, ['token' => $newToken]);
            $saved = BotRegistry::channel($botCode, $botPlatform);
            if ($newToken === '' || $saved === null || $saved['token'] !== $newToken) {
                // Empty or masked input is ignored by the registry: do not claim success.
                throw new InvalidArgumentException(t('bots.registry.token_empty'));
            }
            $testResult = $probeConnection($botCode, $botPlatform);
            $message = t('bots.registry.token_saved');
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
// Telegram status needs network calls: only the channels tab (and JSON) shows it.
$needStatus = $tab === 'channels' || AgentHttp::wantsJson();
$telegramWebhooks = $needStatus ? [
    'staff' => BotClient::telegramGetWebhookInfo('staff'),
    'client' => BotClient::telegramGetWebhookInfo('client'),
] : [];
$telegramMe = $needStatus ? [
    'staff' => BotClient::telegramGetMe('staff'),
    'client' => BotClient::telegramGetMe('client'),
] : [];

$clientAutoCreate = (string)Config::get('bots', 'client_auto_create_on_contact', '0') === '1';
$messengerManagerId = (int)Config::get('bots', 'messenger_manager_user_id', 0);
$messengerAiId = (int)Config::get('bots', 'messenger_ai_employee_id', 0);
$unverifiedTtlDays = max(1, (int)Config::get('bots', 'unverified_ttl_days', 7));
$purgeUnverified = (string)Config::get('bots', 'purge_unverified', '0') === '1';
$staffOptions = class_exists('UsersRepository', false) ? UsersRepository::listEnabledStaff() : [];
$aiEmployees = [];
if (class_exists('AiEmpEmployees', false) && AiEmpEmployees::tableReady()) {
    foreach (AiEmpEmployees::list(['limit' => 200])['items'] as $emp) {
        $eid = (int)($emp['ID'] ?? 0);
        if ($eid < 1) {
            continue;
        }
        $label = trim((string)($emp['user_name'] ?? ''));
        $role = trim((string)($emp['ROLE_TITLE'] ?? ''));
        if ($role !== '') {
            $label = $label !== '' ? ($label . ' — ' . $role) : $role;
        }
        if ($label === '') {
            $label = (string)($emp['UID'] ?? ('#' . $eid));
        }
        $aiEmployees[] = ['id' => $eid, 'label' => $label];
    }
}

$authLog = [];
if (class_exists('BotAuthLogRepository', false) && BotAuthLogRepository::tableReady()) {
    $authLog = BotAuthLogRepository::recent(50);
}

if (AgentHttp::wantsJson()) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && $error !== '') {
        AgentHttp::error($error, 400, $testResult !== null ? ['test' => $testResult] : []);
    }
    AgentHttp::emit([
        'ok' => true,
        'message' => $message,
        'test' => $testResult,
        'max_ssl_insecure' => $maxSsl,
        'max_contact_link' => BotsConfig::maxContactLink(),
        'channels' => $channels,
        'bots' => $registryBots,
        'purposes' => array_keys($purposeCatalog),
        'client_telegram_username' => BotsConfig::clientTelegramUsername(),
        'client_max_bot_url' => BotsConfig::clientMaxBotUrl(),
        'client_auto_create_on_contact' => $clientAutoCreate,
        'messenger_manager_user_id' => $messengerManagerId,
        'messenger_ai_employee_id' => $messengerAiId,
        'unverified_ttl_days' => $unverifiedTtlDays,
        'purge_unverified' => $purgeUnverified,
        'telegram_webhooks' => $telegramWebhooks,
        'telegram_me' => $telegramMe,
        'auth_log' => $authLog,
        'auth_log_cap' => BotAuthLogRepository::MAX_ROWS,
    ]);
}

View::render('settings', [
    'title' => t('bots.settings.title'),
    'message' => $message,
    'error' => $error,
    'testResult' => $testResult,
    'channels' => $channels,
    'registryBots' => $registryBots,
    'purposeCatalog' => $purposeCatalog,
    'maxSsl' => $maxSsl,
    'maxContactLink' => BotsConfig::maxContactLink(),
    'tab' => $tab,
    'clientTelegramUsername' => BotsConfig::clientTelegramUsername(),
    'clientMaxBotUrl' => BotsConfig::clientMaxBotUrl(),
    'clientAutoCreate' => $clientAutoCreate,
    'messengerManagerId' => $messengerManagerId,
    'messengerAiId' => $messengerAiId,
    'unverifiedTtlDays' => $unverifiedTtlDays,
    'purgeUnverified' => $purgeUnverified,
    'staffOptions' => $staffOptions,
    'aiEmployees' => $aiEmployees,
    'telegramWebhooks' => $telegramWebhooks,
    'telegramMe' => $telegramMe,
    'authLog' => $authLog,
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('bots.menu.settings'), 'current' => true],
    ]),
], 'layout', 'bots');
