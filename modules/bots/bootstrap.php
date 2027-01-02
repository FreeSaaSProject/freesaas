<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/BotsConfig.php';
require_once __DIR__ . '/lib/BotRegistry.php';
require_once __DIR__ . '/lib/BotClient.php';
require_once __DIR__ . '/lib/BotEphemeral.php';
require_once __DIR__ . '/lib/BotLinksRepository.php';
require_once __DIR__ . '/lib/BotIdentity.php';
require_once __DIR__ . '/lib/BotSendsRepository.php';
require_once __DIR__ . '/lib/BotDrain.php';
require_once __DIR__ . '/lib/BotPlugins.php';
require_once __DIR__ . '/lib/BotMenuCatalog.php';
require_once __DIR__ . '/lib/BotSend.php';
require_once __DIR__ . '/lib/BotRecipients.php';
require_once __DIR__ . '/lib/BotChatsRepository.php';
require_once __DIR__ . '/lib/BotsAssistantPreview.php';
require_once __DIR__ . '/lib/BotWebhook.php';
require_once __DIR__ . '/lib/BotWebhookUpdatesRepository.php';
require_once __DIR__ . '/lib/BotLinkCodesRepository.php';
require_once __DIR__ . '/lib/BotAuthLogRepository.php';
require_once __DIR__ . '/lib/BotChatState.php';
require_once __DIR__ . '/lib/BotInboundRepository.php';
require_once __DIR__ . '/lib/ClientMessengerLead.php';
require_once __DIR__ . '/lib/ClientMessengerHandoff.php';
require_once __DIR__ . '/lib/BotsAgentOps.php';
require_once __DIR__ . '/lib/BotsCli.php';
require_once __DIR__ . '/lib/BotsAdvisor.php';

BotsAgentOps::register();
BotsCli::register();
ClientMessengerHandoff::register();

if (class_exists('StandbyMode', false)) {
    StandbyMode::muteOutbound('bots');
}

// Delivery chat ids live in base_bot_links — contribute candidates without hardcoding in clients.
EventBus::on('clients.identity.candidates', static function (array $payload): array {
    $type = strtolower(trim((string)($payload['type'] ?? '')));
    $norm = trim((string)($payload['value_norm'] ?? $payload['value'] ?? ''));
    if ($norm === '' || !BotLinksRepository::tableReady()) {
        return $payload;
    }
    $col = BotLinksRepository::columnForChannelType($type);
    if ($col === '') {
        return $payload;
    }
    $ids = is_array($payload['client_ids'] ?? null) ? $payload['client_ids'] : [];
    $have = [];
    foreach ($ids as $id) {
        $have[(int)$id] = true;
    }
    $st = Database::pdo()->prepare(
        'SELECT ID_ENTITY FROM base_bot_links WHERE BOT_SOURCE = ? AND `' . $col . '` = ? ORDER BY ID_ENTITY'
    );
    $st->execute([BotLinksRepository::SOURCE_CLIENT, $norm]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $id) {
        $id = (int)$id;
        if ($id > 0 && empty($have[$id])) {
            $ids[] = $id;
            $have[$id] = true;
        }
    }
    $payload['client_ids'] = array_values(array_map('intval', $ids));
    return $payload;
});

Assets::register('bots', ['css' => ['bots.css']]);

ModuleManager::registerMenuGroup('bots.menu.group', 1100, '/bots/types/staff', '🤖');

$pages = [
    '/bots/types/{audience}' => [
        'permission' => 'bots.view',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET'],
        'file' => 'type.php',
    ],
    '/bots/settings' => [
        'permission' => 'bots.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'settings.php',
    ],
    '/bots/sends' => [
        'permission' => 'bots.view',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET'],
        'file' => 'sends.php',
    ],
    '/bots/sends/{id}' => [
        'permission' => 'bots.view',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET'],
        'file' => 'sends_view.php',
    ],
    '/bots/sends/work' => [
        'permission' => 'bots.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'sends_work.php',
    ],
    '/bots/sends/test' => [
        'permission' => 'bots.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['POST'],
        'file' => 'sends_test.php',
    ],
    '/bots/plugins' => [
        'permission' => 'bots.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET'],
        'file' => 'plugins.php',
    ],
    '/bots/chats' => [
        'permission' => 'bots.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'chats.php',
    ],
    // Staff messaging for personal assistant (no SUPERADMIN gate).
    '/bots/recipients' => [
        'permission' => 'bots.message',
        'methods' => ['GET'],
        'file' => 'recipients.php',
    ],
    '/bots/message' => [
        'permission' => 'bots.message',
        'methods' => ['POST'],
        'file' => 'message.php',
    ],
    '/bots/users/{id}/link-code' => [
        'permission' => 'bots.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['POST'],
        'file' => 'user_link_code.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'bots',
        'methods' => $def['methods'],
        'permission' => $def['permission'],
        'handler' => static function () use ($file): void {
            require base_path('modules/bots/pages/' . $file);
        },
    ];
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

EventBus::on('assistant.write.preview', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    return BotsAssistantPreview::onWritePreview($payload);
});

EventBus::on('assistant.system.hints', static function ($payload) {
    if (!is_array($payload)) {
        return [];
    }
    $opIds = is_array($payload['op_ids'] ?? null) ? $payload['op_ids'] : [];
    $want = false;
    foreach ($opIds as $id) {
        $id = (string)$id;
        if ($id === 'bots.message.send' || $id === 'bots.recipients.list' || strpos($id, 'bots.message.') === 0) {
            $want = true;
            break;
        }
    }
    if (!$want) {
        return $payload;
    }
    $hints = is_array($payload['hints'] ?? null) ? $payload['hints'] : [];
    $hints[] = t('bots.assistant.hint');
    $payload['hints'] = $hints;
    return $payload;
});

Cron::register('bots.sends_drain', [
    'module' => 'bots',
    'label' => 'bots.cron.sends_drain',
    'every' => 5,
    'handler' => static function (): array {
        $r = BotDrain::run(40);
        $errors = (int)($r['errors'] ?? 0);
        return [
            'ok' => $errors === 0,
            'processed' => (int)($r['processed'] ?? 0),
            'sent' => (int)($r['sent'] ?? 0),
            'skipped' => (int)($r['skipped'] ?? 0),
            'errors' => $errors,
            'message' => 'sent=' . (int)($r['sent'] ?? 0) . ' errors=' . $errors,
        ];
    },
]);

ModuleManager::registerRoute('/bots/webhook/telegram/{channel}', [
    'module' => 'bots',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        BotWebhook::handle('telegram', (string)(Router::param('channel') ?? ''));
    },
]);

ModuleManager::registerRoute('/bots/webhook/max/{channel}', [
    'module' => 'bots',
    'methods' => ['POST'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        BotWebhook::handle('max', (string)(Router::param('channel') ?? ''));
    },
]);

$onSend = static function ($payload) {
    return BotSend::onSend($payload);
};
EventBus::on('bots.send', $onSend);
EventBus::on('notify.send', $onSend);

$botSaveFromPost = static function (int $source, int $entityId, array $post, bool $withNoSend): void {
    if ($entityId < 1 || !BotLinksRepository::tableReady()) {
        return;
    }
    // UI forms always send telegram_chat_id / max_user_id. Agent/MCP partial updates often omit
    // them — must not wipe an existing messenger bind (delivery + resolveUser both use bot_links).
    $hasTg = array_key_exists('telegram_chat_id', $post);
    $hasMax = array_key_exists('max_user_id', $post);
    $hasNoSend = $withNoSend && (array_key_exists('BOT_NO_SEND', $post) || array_key_exists('bot_no_send', $post));
    if (!$hasTg && !$hasMax && !$hasNoSend) {
        return;
    }
    $existing = BotLinksRepository::find($source, $entityId) ?? [
        'telegram_chat_id' => '',
        'max_user_id' => '',
        'BOT_NO_SEND' => 0,
    ];
    $data = [
        'telegram_chat_id' => $hasTg
            ? trim((string)$post['telegram_chat_id'])
            : (string)($existing['telegram_chat_id'] ?? ''),
        'max_user_id' => $hasMax
            ? trim((string)$post['max_user_id'])
            : (string)($existing['max_user_id'] ?? ''),
    ];
    if ($withNoSend) {
        if ($hasNoSend) {
            $data['BOT_NO_SEND'] = (!empty($post['BOT_NO_SEND']) || !empty($post['bot_no_send'])) ? 1 : 0;
        } elseif ($hasTg && $hasMax) {
            // Staff HTML form always posts both chat fields; unchecked BOT_NO_SEND is omitted → off.
            $data['BOT_NO_SEND'] = (!empty($post['BOT_NO_SEND']) || !empty($post['bot_no_send'])) ? 1 : 0;
        } else {
            $data['BOT_NO_SEND'] = (int)($existing['BOT_NO_SEND'] ?? 0);
        }
    } else {
        $data['BOT_NO_SEND'] = (int)($existing['BOT_NO_SEND'] ?? 0);
    }
    BotLinksRepository::upsert($source, $entityId, $data);
};

$botEnrichList = static function ($payload, int $source) {
    if (!is_array($payload)) {
        return $payload;
    }
    $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
    if ($items === [] || !BotLinksRepository::tableReady()) {
        return $payload;
    }
    $ids = [];
    foreach ($items as $row) {
        if (is_array($row) && (int)($row['id'] ?? 0) > 0) {
            $ids[] = (int)$row['id'];
        }
    }
    $map = BotLinksRepository::mapForEntities($source, $ids);
    foreach ($items as $i => $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int)($row['id'] ?? 0);
        $link = $map[$id] ?? null;
        $items[$i]['telegram_chat_id'] = $link['telegram_chat_id'] ?? '';
        $items[$i]['max_user_id'] = $link['max_user_id'] ?? '';
    }
    $payload['items'] = $items;
    $cols = is_array($payload['extra_columns'] ?? null) ? $payload['extra_columns'] : [];
    $cols[] = ['key' => 'telegram_chat_id', 'label' => t('bots.user_edit.telegram_chat_id')];
    $cols[] = ['key' => 'max_user_id', 'label' => t('bots.user_edit.max_user_id')];
    $payload['extra_columns'] = $cols;
    return $payload;
};

EventBus::on('core.user_edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $user = $payload['user'] ?? null;
    if (!is_array($user)) {
        return $payload;
    }
    $entity = BotLinksRepository::mergeOnto($user, BotLinksRepository::SOURCE_STAFF);
    $payload['user'] = $entity;
    $secTitle = t('bots.user_edit.sec');
    $secHint = t('bots.user_edit.hint');
    $showNoSend = true;
    ob_start();
    require __DIR__ . '/views/_entity_edit_bot.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('core.user_edit.save', static function ($payload) use ($botSaveFromPost) {
    if (!is_array($payload)) {
        return $payload;
    }
    $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $id = (int)($payload['id'] ?? 0);
    // Never write messenger ids onto base_users.
    unset($data['telegram_chat_id'], $data['max_user_id'], $data['BOT_NO_SEND']);
    $payload['data'] = $data;
    $botSaveFromPost(BotLinksRepository::SOURCE_STAFF, $id, $post, true);
    return $payload;
});

EventBus::on('core.user_edit.profile', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    // Telegram / Max / bot_no_send — director-only on staff profile card.
    if (empty($payload['can_see_sensitive'])) {
        return $payload;
    }
    $user = $payload['user'] ?? null;
    if (!is_array($user)) {
        return $payload;
    }
    $entity = BotLinksRepository::mergeOnto($user, BotLinksRepository::SOURCE_STAFF);
    $payload['user'] = $entity;
    $showNoSend = true;
    ob_start();
    require __DIR__ . '/views/_entity_profile_bot.php';
    $payload['html_channels'] = ($payload['html_channels'] ?? '') . (string)ob_get_clean();
    $uid = (int)($user['id'] ?? $payload['id'] ?? 0);
    if ($uid > 0) {
        $payload['html_page_actions'] = (string)($payload['html_page_actions'] ?? '')
            . '<form method="post" class="inline-form" action="/bots/users/' . $uid . '/link-code">'
            . '<button type="submit" class="btn-secondary">' . e(t('bots.user.link_code')) . '</button>'
            . '</form>';
    }
    return $payload;
});

EventBus::on('core.users.list', static function ($payload) use ($botEnrichList) {
    return $botEnrichList($payload, BotLinksRepository::SOURCE_STAFF);
});

EventBus::on('clients.edit.sections', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $client = $payload['client'] ?? null;
    if (!is_array($client)) {
        return $payload;
    }
    $entity = BotLinksRepository::mergeOnto($client, BotLinksRepository::SOURCE_CLIENT);
    $payload['client'] = $entity;
    $secTitle = t('bots.client_edit.sec');
    $secHint = t('bots.client_edit.hint');
    $showNoSend = false;
    ob_start();
    require __DIR__ . '/views/_entity_edit_bot.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('clients.edit.save', static function ($payload) use ($botSaveFromPost) {
    if (!is_array($payload)) {
        return $payload;
    }
    $post = is_array($payload['post'] ?? null) ? $payload['post'] : [];
    $id = (int)($payload['id'] ?? 0);
    $botSaveFromPost(BotLinksRepository::SOURCE_CLIENT, $id, $post, false);
    return $payload;
});

EventBus::on('clients.deleted', static function ($payload) {
    if (!is_array($payload) || !BotLinksRepository::tableReady()) {
        return $payload;
    }
    $ids = [];
    foreach ((array)($payload['ids'] ?? []) as $id) {
        $id = (int)$id;
        if ($id > 0) {
            $ids[] = $id;
        }
    }
    if ($ids === []) {
        return $payload;
    }
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $params = array_merge([BotLinksRepository::SOURCE_CLIENT], $ids);
    Database::pdo()->prepare(
        "DELETE FROM base_bot_links WHERE BOT_SOURCE = ? AND ID_ENTITY IN ($placeholders)"
    )->execute($params);
    if (class_exists('BotInboundRepository', false) && BotInboundRepository::tableReady()) {
        Database::pdo()->prepare(
            "DELETE FROM base_bot_inbound WHERE CLIENT_ID IN (" . implode(',', array_fill(0, count($ids), '?')) . ")"
        )->execute($ids);
    }
    return $payload;
});

EventBus::on('clients.view.profile', static function ($payload) {
    if (!is_array($payload)) {
        return $payload;
    }
    $client = $payload['client'] ?? null;
    if (!is_array($client)) {
        return $payload;
    }
    $entity = BotLinksRepository::mergeOnto($client, BotLinksRepository::SOURCE_CLIENT);
    $payload['client'] = $entity;
    $showNoSend = false;
    ob_start();
    require __DIR__ . '/views/_entity_profile_bot.php';
    $payload['html'] = ($payload['html'] ?? '') . (string)ob_get_clean();
    return $payload;
});

EventBus::on('clients.list', static function ($payload) use ($botEnrichList) {
    return $botEnrichList($payload, BotLinksRepository::SOURCE_CLIENT);
});

Health::register('bots.tokens', 'bots', static function (): array {
    if (BotsConfig::anyTokenConfigured()) {
        return [
            'status' => 'ok',
            'message' => t('bots.health.ok'),
            'meta' => ['channels' => BotsConfig::listForUi()],
        ];
    }
    return [
        'status' => 'skipped',
        'error_code' => 'bots_token_unconfigured',
        'message' => t('bots.health.missing'),
        'meta' => ['hint' => '/bots/settings'],
    ];
}, 'Bot tokens');

Health::register('bots.webhook_secrets', 'bots', static function (): array {
    $missing = BotsConfig::channelsMissingSecret();
    if ($missing === []) {
        if (!BotsConfig::anyTokenConfigured()) {
            return [
                'status' => 'skipped',
                'message' => t('bots.health.secrets_skipped'),
            ];
        }
        return [
            'status' => 'ok',
            'message' => t('bots.health.secrets_ok'),
        ];
    }
    return [
        'status' => 'degraded',
        'error_code' => 'bots_webhook_secret_missing',
        'message' => t('bots.health.secrets_missing', ['channels' => implode(', ', $missing)]),
        'meta' => [
            'channels' => $missing,
            'hint' => '/bots/settings',
            'allow_unsigned' => BotsConfig::allowUnsignedWebhooks(),
        ],
    ];
}, 'Bot webhook secrets');

Health::register('bots.queue', 'bots', static function (): array {
    if (!BotSendsRepository::tableReady()) {
        return [
            'status' => 'fail',
            'message' => t('bots.health.queue_missing'),
        ];
    }
    $n = BotSendsRepository::countPending();
    return [
        'status' => 'ok',
        'message' => t('bots.health.queue', ['n' => $n]),
        'meta' => ['pending' => $n],
    ];
}, 'Bot outbound queue');

// Modules that boot before `bots` (e.g. assistant) wait on this to register BotPlugins.
EventBus::emit('bots.ready', ['module' => 'bots']);


EventBus::on('client_portal.sections', static function (array $payload): array {
    $sections = is_array($payload['sections'] ?? null) ? $payload['sections'] : [];
    $sections[] = [
        'id' => 'messengers',
        'module' => 'bots',
        'title' => t('bots.portal.section'),
        'weight' => 12,
        'nav' => true,
        'home_card' => true,
    ];
    $payload['sections'] = $sections;
    return $payload;
});

EventBus::on('client_portal.home', static function (array $payload): array {
    $cards = is_array($payload['cards'] ?? null) ? $payload['cards'] : [];
    foreach ($cards as $i => $card) {
        if (!is_array($card) || (string)($card['id'] ?? '') !== 'messengers') {
            continue;
        }
        $cards[$i]['html'] = '<p class="muted">' . e(t('bots.portal.home_card')) . '</p>';
    }
    $payload['cards'] = $cards;
    return $payload;
});

EventBus::on('client_portal.render', static function (array $payload): array {
    if ((string)($payload['section'] ?? '') !== 'messengers') {
        return $payload;
    }
    $clientId = (int)($payload['client_id'] ?? 0);
    $row = null;
    if (class_exists('BotLinksRepository', false) && BotLinksRepository::tableReady()) {
        $row = BotLinksRepository::find(BotLinksRepository::SOURCE_CLIENT, $clientId);
    }
    ob_start();
    echo '<h2>' . e(t('bots.portal.section')) . '</h2>';
    echo '<p class="muted">' . e(t('bots.portal.hint')) . '</p>';
    $tg = is_array($row) ? (string)($row['telegram_chat_id'] ?? '') : '';
    $max = is_array($row) ? (string)($row['max_user_id'] ?? '') : '';
    if ($tg === '' && $max === '') {
        echo '<p class="muted">' . e(t('bots.portal.empty')) . '</p>';
    } else {
        echo '<ul>';
        if ($tg !== '') {
            echo '<li>Telegram: ' . e($tg) . '</li>';
        }
        if ($max !== '') {
            echo '<li>Max: ' . e($max) . '</li>';
        }
        echo '</ul>';
    }
    $payload['html'] = (string)ob_get_clean();
    return $payload;
});

// Recommendations: this module reports its own state to the advisor.
EventBus::on('advisor.collect', [BotsAdvisor::class, 'collect']);
