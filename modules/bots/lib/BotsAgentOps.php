<?php
declare(strict_types=1);

/**
 * Surface A (/agent/bots/*) repair ops — agent_token, secrets masked in responses.
 */
final class BotsAgentOps
{
    public static function register(): void
    {
        require_once __DIR__ . '/BotLinkCodesRepository.php';
        require_once __DIR__ . '/BotLinksRepository.php';
        require_once __DIR__ . '/BotIdentity.php';
        require_once base_path('modules/core/lib/UsersRepository.php');

        AgentOps::registerModuleOp('GET', '/agent/bots/settings', 'bots.settings.get', [self::class, 'settingsGet'], [
            'description' => 'Bot channel tokens/secrets (masked) + webhook paths',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/bots/settings', 'bots.settings.save', [self::class, 'settingsSave'], [
            'description' => 'Save bots.ini channels; empty secret auto-generates when token set',
            'body' => [
                'staff_max_token',
                'staff_max_webhook_secret',
                'client_telegram_username',
                'client_max_bot_url',
                'allow_unsigned_webhooks',
                'max_ssl_insecure',
                'max_contact_link',
                'client_auto_create_on_contact',
                'messenger_manager_user_id',
                'messenger_ai_employee_id',
                'unverified_ttl_days',
                'purge_unverified',
            ],
        ]);
        AgentOps::registerModuleOp('GET', '/agent/bots/registry', 'bots.registry.get', [self::class, 'registryGet'], [
            'description' => 'Bot registry: dedicated + legacy bots (tokens masked), purposes catalog',
        ]);
        AgentOps::registerModuleOp('POST', '/agent/bots/registry', 'bots.registry.save', [self::class, 'registrySave'], [
            'description' => 'Create/update/delete a dedicated bot; body: action=save|delete, code, platform, audience, title, token, webhook_secret, purposes (csv)',
            'body' => ['action', 'code', 'platform', 'audience', 'title', 'token', 'webhook_secret', 'purposes'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/bots/webhook/subscribe', 'bots.webhook.subscribe', [self::class, 'webhookSubscribe'], [
            'description' => 'Register Max/Telegram webhook with secret from ini (autogen if empty); code= selects a registry bot (default: audience)',
            'body' => ['code', 'audience', 'platform', 'url'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/bots/test', 'bots.test', [self::class, 'test'], [
            'description' => 'Probe a bot token on the platform (Max GET /me + subscriptions, Telegram getMe + getWebhookInfo) or send one real test message; body: code, platform, mode=connection|send, for send: chat_id or user_id (staff, linked chat), optional text',
            'body' => ['code', 'platform', 'mode', 'chat_id', 'user_id', 'text'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/bots/link-code', 'bots.link_code', [self::class, 'linkCode'], [
            'description' => 'Create one-time link code; body: target=login|client:ID, optional ttl',
            'body' => ['target', 'ttl'],
        ]);
        AgentOps::registerModuleOp('POST', '/agent/bots/unlink', 'bots.unlink', [self::class, 'unlink'], [
            'description' => 'Unlink messenger chat; body: target=login|client:ID, optional platform',
            'body' => ['target', 'platform'],
        ]);

        $routes = [
            '/agent/bots/settings' => ['GET', 'POST'],
            '/agent/bots/registry' => ['GET', 'POST'],
            '/agent/bots/webhook/subscribe' => ['POST'],
            '/agent/bots/test' => ['POST'],
            '/agent/bots/link-code' => ['POST'],
            '/agent/bots/unlink' => ['POST'],
        ];
        foreach ($routes as $path => $methods) {
            ModuleManager::registerRoute($path, [
                'module' => 'bots',
                'public' => true,
                'csrf' => false,
                'methods' => $methods,
                'handler' => static function (): void {
                    require_once base_path('app/agent_http.php');
                },
            ]);
        }
    }

    /** @return array<string,mixed> */
    public static function settingsGet(): array
    {
        $out = [
            'ok' => true,
            'channels' => BotsConfig::listForUi(),
            'client_telegram_username' => BotsConfig::clientTelegramUsername(),
            'client_max_bot_url' => BotsConfig::clientMaxBotUrl(),
            'allow_unsigned_webhooks' => BotsConfig::allowUnsignedWebhooks(),
            'max_ssl_insecure' => BotsConfig::maxSslInsecure(),
            'max_contact_link' => BotsConfig::maxContactLink(),
            'client_auto_create_on_contact' => (string)Config::get('bots', 'client_auto_create_on_contact', '0') === '1',
            'messenger_manager_user_id' => (int)Config::get('bots', 'messenger_manager_user_id', 0),
            'messenger_ai_employee_id' => (int)Config::get('bots', 'messenger_ai_employee_id', 0),
            'unverified_ttl_days' => max(1, (int)Config::get('bots', 'unverified_ttl_days', 7)),
            'purge_unverified' => (string)Config::get('bots', 'purge_unverified', '0') === '1',
            'missing_secrets' => BotsConfig::channelsMissingSecret(),
            'http' => 200,
        ];
        // Live Telegram webhook probe (staff + client) — helps catch “outbound works, inbound dead”.
        $out['telegram_webhooks'] = [
            'staff' => BotClient::telegramGetWebhookInfo('staff'),
            'client' => BotClient::telegramGetWebhookInfo('client'),
        ];
        $out['telegram_me'] = [
            'staff' => BotClient::telegramGetMe('staff'),
            'client' => BotClient::telegramGetMe('client'),
        ];
        return $out;
    }

    /** @return array<string,mixed> */
    public static function settingsSave(): array
    {
        $in = AgentOps::requestInput();
        try {
            BotsConfig::saveFromPost($in);
            if (array_key_exists('allow_unsigned_webhooks', $in)) {
                $on = !empty($in['allow_unsigned_webhooks'])
                    && !in_array(strtolower((string)$in['allow_unsigned_webhooks']), ['0', 'false', 'no', ''], true);
                Config::set('bots', 'allow_unsigned_webhooks', $on ? '1' : '0');
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return array_merge(self::settingsGet(), ['message' => 'saved']);
    }

    /** @return array<string,mixed> */
    public static function registryGet(): array
    {
        $catalog = [];
        foreach (BotRegistry::purposeCatalog() as $id => $meta) {
            $catalog[] = [
                'id' => $id,
                'label' => $meta['label'] !== '' ? t($meta['label']) : $id,
                'module' => $meta['module'],
            ];
        }
        return [
            'ok' => true,
            'bots' => BotRegistry::listForUi(),
            'purposes' => $catalog,
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function registrySave(): array
    {
        $in = AgentOps::requestInput();
        $action = strtolower(trim((string)($in['action'] ?? 'save')));
        $code = strtolower(trim((string)($in['code'] ?? '')));
        $platform = strtolower(trim((string)($in['platform'] ?? '')));
        try {
            if ($action === 'delete') {
                BotRegistry::delete($code, $platform);
            } elseif ($action === 'save') {
                $fields = [];
                foreach (['audience', 'title', 'token', 'webhook_secret', 'purposes'] as $k) {
                    if (array_key_exists($k, $in)) {
                        $fields[$k] = $in[$k];
                    }
                }
                BotRegistry::save($code, $platform, $fields);
            } else {
                return ['ok' => false, 'error' => 'action must be save|delete', 'http' => 400];
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return array_merge(self::registryGet(), ['message' => $action === 'delete' ? 'deleted' : 'saved']);
    }

    /** @return array<string,mixed> */
    public static function webhookSubscribe(): array
    {
        $in = AgentOps::requestInput();
        $audience = strtolower(trim((string)($in['code'] ?? $in['audience'] ?? 'staff')));
        $platform = strtolower(trim((string)($in['platform'] ?? '')));
        if ($platform === '') {
            return ['ok' => false, 'error' => 'platform required (telegram|max)', 'http' => 400];
        }
        $url = trim((string)($in['url'] ?? ''));
        if ($url === '') {
            $origin = AgentOps::publicOrigin();
            if ($origin === '') {
                return [
                    'ok' => false,
                    'error' => 'Cannot build webhook URL — set app.admin_host or pass url=',
                    'http' => 400,
                ];
            }
            $url = $origin . '/bots/webhook/' . $platform . '/' . $audience;
        }
        $res = BotClient::subscribeWebhook($audience, $platform, $url);
        $res['http'] = $res['ok'] ? 200 : 400;
        $res['has_secret'] = true;
        unset($res['data']); // keep response small; no secret leak

        return $res;
    }

    /** @return array<string,mixed> */
    public static function test(): array
    {
        $in = AgentOps::requestInput();
        $code = strtolower(trim((string)($in['code'] ?? $in['audience'] ?? '')));
        $platform = strtolower(trim((string)($in['platform'] ?? '')));
        $mode = strtolower(trim((string)($in['mode'] ?? 'connection')));
        if (BotRegistry::channel($code, $platform) === null) {
            return ['ok' => false, 'error' => 'unknown bot code/platform', 'http' => 400];
        }
        if ($mode === 'connection') {
            $origin = AgentOps::publicOrigin();
            $res = BotClient::testConnection($code, $platform, $origin !== '' ? $origin . BotRegistry::webhookPath($code, $platform) : '');
            $res['http'] = $res['ok'] ? 200 : 502;
            return $res;
        }
        if ($mode !== 'send') {
            return ['ok' => false, 'error' => 'mode must be connection|send', 'http' => 400];
        }
        $chatId = trim((string)($in['chat_id'] ?? ''));
        if ($chatId === '') {
            $uid = (int)($in['user_id'] ?? 0);
            if ($uid > 0 && BotLinksRepository::tableReady()) {
                $targets = BotLinksRepository::targets(BotLinksRepository::SOURCE_STAFF, $uid);
                $chatId = (string)($targets[$platform] ?? '');
            }
        }
        if ($chatId === '') {
            return ['ok' => false, 'error' => 'chat_id or a linked staff user_id required', 'http' => 400];
        }
        $text = trim((string)($in['text'] ?? ''));
        $res = BotClient::testSend($code, $platform, $chatId, $text !== '' ? mb_substr($text, 0, 500) : 'FreeSaaS test message');
        $res['http'] = $res['ok'] ? 200 : 502;
        return $res;
    }

    /** @return array<string,mixed> */
    public static function linkCode(): array
    {
        $in = AgentOps::requestInput();
        $parsed = self::parseTarget((string)($in['target'] ?? ''));
        if ($parsed === null) {
            return ['ok' => false, 'error' => 'target required (login or client:ID)', 'http' => 400];
        }
        $ttl = isset($in['ttl']) ? (int)$in['ttl'] : BotLinkCodesRepository::TTL_SECONDS;
        try {
            $code = BotLinkCodesRepository::create($parsed['source'], $parsed['entity_id'], $ttl);
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage(), 'http' => 400];
        }

        return [
            'ok' => true,
            'code' => $code['code'],
            'expires_at' => $code['expires_at'],
            'ttl_seconds' => $code['ttl_seconds'],
            'bot_source' => $parsed['source'],
            'id_entity' => $parsed['entity_id'],
            'http' => 200,
        ];
    }

    /** @return array<string,mixed> */
    public static function unlink(): array
    {
        $in = AgentOps::requestInput();
        $parsed = self::parseTarget((string)($in['target'] ?? ''));
        if ($parsed === null) {
            return ['ok' => false, 'error' => 'target required (login or client:ID)', 'http' => 400];
        }
        $platform = strtolower(trim((string)($in['platform'] ?? '')));
        if ($platform !== '' && !in_array($platform, BotsConfig::PLATFORMS, true)) {
            return ['ok' => false, 'error' => 'platform must be telegram|max', 'http' => 400];
        }
        BotLinksRepository::unbindPlatform($parsed['source'], $parsed['entity_id'], $platform);

        return [
            'ok' => true,
            'unlinked' => true,
            'bot_source' => $parsed['source'],
            'id_entity' => $parsed['entity_id'],
            'platform' => $platform === '' ? 'all' : $platform,
            'http' => 200,
        ];
    }

    /** @return array{source:int,entity_id:int}|null */
    private static function parseTarget(string $target): ?array
    {
        $target = trim($target);
        if ($target === '') {
            return null;
        }
        if (stripos($target, 'client:') === 0) {
            $id = (int)substr($target, 7);
            if ($id < 1) {
                return null;
            }

            return ['source' => BotLinksRepository::SOURCE_CLIENT, 'entity_id' => $id];
        }
        $row = UsersRepository::findByLogin($target);
        if ($row === null) {
            return null;
        }

        return ['source' => BotLinksRepository::SOURCE_STAFF, 'entity_id' => (int)$row['id']];
    }
}
