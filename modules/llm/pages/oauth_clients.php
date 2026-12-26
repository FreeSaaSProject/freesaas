<?php
declare(strict_types=1);

$message = '';
$error = '';
$newSecret = '';

$base = OAuthServer::publicBaseUrl();
$mcpUrl = OAuthServer::mcpUrl();
$endpoints = [
    'mcp' => $mcpUrl,
    'authorize' => OAuthServer::authorizeUrl(),
    'token' => OAuthServer::tokenUrl(),
    'register' => OAuthServer::registerUrl(),
    'revoke' => OAuthServer::revokeUrl(),
    'oauth_as_metadata' => $base . '/.well-known/oauth-authorization-server',
    'oauth_resource_metadata' => $base . '/.well-known/oauth-protected-resource',
    'openapi' => OAuthServer::openapiUrl(),
    'api_tools' => $base . '/llm/api/tools',
];

// Tokens do not store issuer/domain; OAuth issuer is publicBaseUrl(). Warn when admin UI host differs.
$oauthHost = strtolower((string)(parse_url($base, PHP_URL_HOST) ?: ''));
$reqHost = strtolower(trim((string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '')));
if (strpos($reqHost, ',') !== false) {
    $reqHost = trim(explode(',', $reqHost)[0]);
}
if (strpos($reqHost, ':') !== false && !preg_match('/^\[[^\]]+\]/', $reqHost)) {
    $reqHost = explode(':', $reqHost)[0];
}
$hostMismatch = $oauthHost !== '' && $reqHost !== '' && $oauthHost !== $reqHost;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string)($_POST['action'] ?? '');
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        if (OAuthClientsRepository::delete($id)) {
            $message = t('llm.oauth.deleted');
        } else {
            $error = t('llm.oauth.err.not_found');
        }
    } elseif ($action === 'agents_save') {
        // Empty list is a valid choice ("nobody"); "all" keeps the legacy behaviour (every trusted agent).
        $ids = ((string)($_POST['agents_mode'] ?? 'all')) === 'all' ? null : array_values((array)($_POST['agents'] ?? []));
        try {
            OAuthAgentPolicy::save($ids);
            $message = t('llm.agents.saved', ['n' => OAuthAgentPolicy::revokeDisallowed()]);
        } catch (Throwable $e) {
            $error = t('llm.agents.err.save');
        }
    } elseif ($action === 'access_save') {
        try {
            OAuthOpScope::save(
                !empty($_POST['deny_superadmin']),
                array_values((array)($_POST['classes'] ?? [])),
                preg_split('/[\s,]+/', (string)($_POST['modules'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                preg_split('/[\s,]+/', (string)($_POST['ops'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [],
                (string)($_POST['refresh_reuse'] ?? 'log'),
                (string)($_POST['scope'] ?? 'oauth')
            );
            if (($_POST['scope'] ?? '') === 'model') {
                Config::set('llm', 'model_own_opt_in', !empty($_POST['own_opt_in']) ? '1' : '0');
            }
            $message = t('llm.access.saved');
        } catch (Throwable $e) {
            $error = t('llm.agents.err.save');
        }
    } elseif ($action === 'revoke_connection') {
        $id = (int)($_POST['id'] ?? 0);
        if (OAuthTokensRepository::revokeById($id)) {
            $message = t('llm.oauth.connection_revoked');
        } else {
            $error = t('llm.oauth.err.connection_not_found');
        }
    }
}

$clients = OAuthClientsRepository::listAll();
$connections = OAuthTokensRepository::listActiveConnections();

if (AgentHttp::wantsJson()) {
    AgentHttp::emit([
        'ok' => true,
        'clients' => array_map(static function (array $c): array {
            unset($c['client_secret_hash']);
            return $c;
        }, $clients),
        'connections' => $connections,
        'endpoints' => $endpoints,
        'agents' => [
            'restricted' => OAuthAgentPolicy::restricted(),
            'profiles' => OAuthAgentPolicy::matrix(),
        ],
        'access' => [
            'superadmin_ops_denied' => OAuthOpScope::superadminDenied(),
            'deny_classes' => OAuthOpScope::denyClasses(),
            'deny_modules' => OAuthOpScope::denyModules(),
            'deny_ops' => OAuthOpScope::denyOps(),
            'refresh_reuse' => OAuthTokensRepository::reuseMode(),
            'preview' => OAuthOpScope::preview(),
            'external_models' => [
                'superadmin_ops_denied' => OAuthOpScope::superadminDenied('model'),
                'deny_classes' => OAuthOpScope::denyClasses('model'),
                'deny_modules' => OAuthOpScope::denyModules('model'),
                'deny_ops' => OAuthOpScope::denyOps('model'),
                'preview' => OAuthOpScope::preview('model'),
            ],
        ],
    ]);
    return;
}

$tabs = [
    'connect' => t('llm.oauth.tab.connect'),
    'clients' => t('llm.oauth.tab.clients'),
    'connections' => t('llm.oauth.tab.connections'),
    'agents' => t('llm.oauth.tab.agents'),
    'access' => t('llm.oauth.tab.access'),
];
$tab = trim((string)($_GET['tab'] ?? ''));
if (!isset($tabs[$tab])) {
    $tab = 'connect';
}

View::render('oauth_clients', [
    'title' => t('llm.oauth.title'),
    'tab' => $tab,
    'tabs' => $tabs,
    'message' => $message,
    'error' => $error,
    'clients' => $clients,
    'connections' => $connections,
    'access_preview' => $tab === 'access' ? ['oauth' => OAuthOpScope::preview(), 'model' => OAuthOpScope::preview('model')] : [],
    'agents_restricted' => OAuthAgentPolicy::restricted(),
    'agents_matrix' => OAuthAgentPolicy::matrix(),
    'endpoints' => $endpoints,
    'mcpUrl' => $mcpUrl,
    'oauthBase' => $base,
    'hostMismatch' => $hostMismatch,
    'requestHost' => $reqHost,
    'oauthHost' => $oauthHost,
    'assistant_enabled' => ModuleManager::isEnabled('assistant'),
    'breadcrumbs' => Breadcrumbs::withHome([
        ['label' => t('llm.menu.group'), 'href' => '/llm/tokens'],
        ['label' => t('llm.menu.oauth'), 'current' => true],
    ]),
], 'layout', 'llm');
