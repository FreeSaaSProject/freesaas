<?php
declare(strict_types=1);

require_once __DIR__ . '/lib/LlmConfig.php';
require_once __DIR__ . '/lib/LlmUsage.php';
require_once __DIR__ . '/lib/LlmClient.php';
require_once __DIR__ . '/lib/OAuthServer.php';
require_once __DIR__ . '/lib/OAuthClientsRepository.php';
require_once __DIR__ . '/lib/OAuthTokensRepository.php';
require_once __DIR__ . '/lib/OAuthAgentPolicy.php';
require_once __DIR__ . '/lib/OAuthOpScope.php';
require_once __DIR__ . '/lib/BearerAuth.php';
require_once __DIR__ . '/lib/McpPeer.php';
require_once __DIR__ . '/lib/McpServer.php';
require_once __DIR__ . '/lib/OpenApiBuilder.php';
require_once __DIR__ . '/lib/LlmAgentOps.php';
require_once __DIR__ . '/lib/LlmAdvisor.php';
require_once __DIR__ . '/lib/LlmSecurityAccess.php';

Assets::register('llm', ['css' => ['llm.css']]);

LlmAgentOps::register();

if (class_exists('StandbyMode', false)) {
    StandbyMode::muteOutbound('llm');
}

$llmHome = ModuleManager::isEnabled('assistant') ? '/assistant' : '/llm/tokens';
// First rail section — the assistant is a base staff surface (ahead of Desktop).
ModuleManager::registerMenuGroup('llm.menu.group', 50, $llmHome, '✨');

$pages = [
    '/llm/tokens' => [
        'permission' => 'llm.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'tokens_list.php',
    ],
    '/llm/tokens/new' => [
        'permission' => 'llm.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'tokens_edit.php',
    ],
    '/llm/tokens/{id}' => [
        'permission' => 'llm.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'tokens_edit.php',
    ],
    '/llm/usage' => [
        'permission' => 'llm.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'usage.php',
    ],
    '/llm/chat' => [
        'permission' => 'llm.use',
        'methods' => ['POST'],
        'file' => 'chat.php',
    ],
    '/llm/oauth' => [
        'permission' => 'llm.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'oauth_clients.php',
    ],
    '/llm/oauth/new' => [
        'permission' => 'llm.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'oauth_client_edit.php',
    ],
    '/llm/oauth/{id}' => [
        'permission' => 'llm.manage',
        'capability' => 'SUPERADMIN_ACCESS',
        'methods' => ['GET', 'POST'],
        'file' => 'oauth_client_edit.php',
    ],
    '/llm/openapi.json' => [
        'public' => true,
        'methods' => ['GET', 'OPTIONS'],
        'file' => 'openapi.php',
    ],
    '/llm/mcp' => [
        'public' => true,
        'csrf' => false,
        'methods' => ['GET', 'POST', 'DELETE', 'OPTIONS'],
        'file' => 'mcp.php',
    ],
    '/llm/api/tools' => [
        'public' => true,
        'methods' => ['GET', 'OPTIONS'],
        'file' => 'api_tools.php',
    ],
    '/llm/api/tools/call' => [
        'public' => true,
        'csrf' => false,
        'methods' => ['POST', 'OPTIONS'],
        'file' => 'api_tools.php',
    ],
];

foreach ($pages as $path => $def) {
    $file = (string)$def['file'];
    $route = [
        'module' => 'llm',
        'methods' => $def['methods'],
        'handler' => static function () use ($file): void {
            require base_path('modules/llm/pages/' . $file);
        },
    ];
    if (!empty($def['public'])) {
        $route['public'] = true;
    }
    if (array_key_exists('csrf', $def)) {
        $route['csrf'] = $def['csrf'];
    }
    if (!empty($def['permission'])) {
        $route['permission'] = $def['permission'];
    }
    if (!empty($def['capability'])) {
        $route['capability'] = $def['capability'];
    }
    ModuleManager::registerRoute($path, $route);
}

ModuleManager::registerRoute('/oauth/authorize', [
    'module' => 'llm',
    'methods' => ['GET', 'POST'],
    'public' => true,
    'handler' => static function (): void {
        require base_path('modules/llm/pages/oauth_authorize.php');
    },
]);

ModuleManager::registerRoute('/oauth/token', [
    'module' => 'llm',
    'methods' => ['POST', 'OPTIONS'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/llm/pages/oauth_token.php');
    },
]);

ModuleManager::registerRoute('/oauth/revoke', [
    'module' => 'llm',
    'methods' => ['POST', 'OPTIONS'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/llm/pages/oauth_revoke.php');
    },
]);

ModuleManager::registerRoute('/oauth/register', [
    'module' => 'llm',
    'methods' => ['POST', 'OPTIONS'],
    'public' => true,
    'csrf' => false,
    'handler' => static function (): void {
        require base_path('modules/llm/pages/oauth_register.php');
    },
]);

$oauthMeta = [
    '/.well-known/oauth-authorization-server',
    '/.well-known/openid-configuration',
    '/.well-known/oauth-protected-resource',
    '/.well-known/oauth-protected-resource/llm/mcp',
    McpPeer::CARD_PATH,
];
foreach ($oauthMeta as $metaPath) {
    ModuleManager::registerRoute($metaPath, [
        'module' => 'llm',
        'methods' => ['GET', 'OPTIONS'],
        'public' => true,
        'handler' => static function (): void {
            require base_path('modules/llm/pages/oauth_metadata.php');
        },
    ]);
}

Health::register('llm.profile', 'llm', static function (): array {
    if (LlmConfig::hasReadyProfile()) {
        $cfg = LlmConfig::resolve(null);
        return [
            'status' => 'ok',
            'message' => t('llm.health.ok'),
            'meta' => ['profile' => $cfg['id'] ?? '', 'model' => $cfg['model_chat'] ?? ''],
        ];
    }
    return [
        'status' => 'skipped',
        'error_code' => 'llm_profile_unconfigured',
        'message' => t('llm.health.missing'),
        'meta' => ['hint' => '/llm/tokens'],
    ];
}, 'LLM default profile');

Health::register('llm.oauth', 'llm', static function (): array {
    if (!OAuthClientsRepository::tableReady()) {
        return [
            'status' => 'fail',
            'message' => 'OAuth tables missing — run migrate',
        ];
    }
    $n = count(OAuthClientsRepository::listAll());
    return [
        'status' => 'ok',
        'message' => t('llm.oauth.health', ['n' => $n]),
        'meta' => [
            'clients' => $n,
            'authorize' => OAuthServer::authorizeUrl(),
            'mcp' => OAuthServer::mcpUrl(),
        ],
    ];
}, 'OAuth / MCP adapter');

// Recommendations: this module reports its own state to the advisor.
EventBus::on('advisor.collect', [LlmAdvisor::class, 'collect']);
EventBus::on('security.access.collect', [LlmSecurityAccess::class, 'onCollect']);
// External agents (OAuth/MCP bearer) get a narrower tool catalog than the same user in the staff UI.
EventBus::on('assistant.tools.catalog', [OAuthOpScope::class, 'onCatalog']);
EventBus::on('assistant.tool.guard', [OAuthOpScope::class, 'onGuard']);
// The in-app assistant offers fewer tools while it talks to an external model ([llm] model_deny_*).
EventBus::on('assistant.tools.model', [OAuthOpScope::class, 'onModelCatalog']);

// Logout-all / disable / role-password change also ends OAuth/MCP grants (opt-in: [app] oauth_revoke_on_epoch=1).
EventBus::on('core.auth.epoch_bumped', static function (array $p): array {
    if ((string)Config::get('app', 'oauth_revoke_on_epoch', '0') === '1') {
        OAuthTokensRepository::revokeAllForUser((int)($p['user_id'] ?? 0));
    }
    return $p;
});
