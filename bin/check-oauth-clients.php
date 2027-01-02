#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * OAuth client compatibility regressions: callbacks, CIMD allowlist, SSRF.
 * Does not write OAuth clients. Live CIMD fetch runs unless --offline.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!is_dir(dirname(__DIR__) . '/modules/llm')) {
    echo "SKIP modules/llm is not on disk\n";
    exit(0);
}
require_once dirname(__DIR__) . '/modules/llm/lib/OAuthServer.php';

$offline = in_array('--offline', $argv, true);
$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";
        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

$clients = [
    'chatgpt' => [
        'cimd' => 'https://chatgpt.com/oauth/client.json',
        'callbacks' => [
            'https://chatgpt.com/connector_platform_oauth_redirect',
            'https://chat.openai.com/connector_platform_oauth_redirect',
        ],
    ],
    'codex' => [
        'cimd' => 'https://chatgpt.com/oauth/codex/client.json',
        'callbacks' => [
            'http://127.0.0.1:1455/callback',
            'http://localhost:1455/callback',
        ],
    ],
    'claude' => [
        'cimd' => 'https://claude.ai/oauth/mcp-oauth-client-metadata',
        'callbacks' => [
            'https://claude.ai/api/mcp/auth_callback',
            'https://claude.com/api/mcp/auth_callback',
        ],
    ],
    'claude-code' => [
        'cimd' => 'https://claude.ai/oauth/claude-code-oauth-client-metadata',
        'callbacks' => [
            'http://127.0.0.1:3118/callback',
            'http://localhost:3118/callback',
        ],
    ],
    'antigravity' => [
        'cimd' => 'https://antigravity.google/oauth/client-metadata.json',
        'callbacks' => [
            'https://antigravity.google/oauth-callback',
            'https://antigravity.google.com/oauth/callback',
        ],
    ],
    'cursor' => [
        'cimd' => 'https://cursor.com/oauth/mcp-client.json',
        'callbacks' => [
            'https://www.cursor.com/agents/mcp/oauth/callback',
            'https://www.cursor.com/bot/mcp/oauth/callback',
            'http://localhost:8787/callback',
            'http://127.0.0.1:8787/callback',
            'cursor://anysphere.cursor-mcp/oauth/callback',
        ],
    ],
    'vscode' => [
        'cimd' => 'https://vscode.dev/oauth/client-metadata.json',
        'callbacks' => [
            'http://127.0.0.1:33418/',
            'https://vscode.dev/redirect',
            'https://insiders.vscode.dev/redirect',
        ],
    ],
    'zed' => [
        'cimd' => 'https://zed.dev/oauth/client-metadata.json',
        'callbacks' => ['http://127.0.0.1:54321/callback'],
    ],
    'goose' => [
        'cimd' => 'https://goose-docs.ai/oauth/client-metadata.json',
        'callbacks' => [
            'http://127.0.0.1:3000/oauth_callback',
            'http://[::1]:3000/oauth_callback',
        ],
    ],
    'opencode' => [
        'cimd' => 'https://opencode.ai/oauth/opencode/client.json',
        'callbacks' => [
            'http://127.0.0.1:19876/callback',
            'http://localhost:19876/callback',
            'http://127.0.0.1:19876/mcp/oauth/callback',
        ],
    ],
    'kiro' => [
        'cimd' => 'https://kiro.dev/oauth/client-metadata.json',
        'callbacks' => [
            'http://localhost:3128/oauth/callback',
            'http://127.0.0.1:3128/kiro-mcp/oauth/callback',
        ],
    ],
    'pi' => [
        'cimd' => 'https://pi.dev/oauth/client.json',
        'callbacks' => [
            'http://127.0.0.1:1455/callback',
            'http://localhost:1455/callback',
        ],
    ],
    'hermes' => [
        'cimd' => 'https://nousresearch.github.io/hermes-agent/docs/oauth/client-metadata.json',
        'callbacks' => [
            'http://127.0.0.1:27890/callback',
            'http://localhost:27894/callback',
        ],
    ],
    'copilot-desktop' => [
        'cimd' => 'https://github.com/copilot/desktop/client-metadata.json',
        'callbacks' => [
            'github-app://oauth/callback',
            'http://127.0.0.1:33418/',
            'http://127.0.0.1:33418/callback',
        ],
    ],
    'copilot-cli' => [
        'cimd' => 'https://github.com/copilot/cli/client-metadata.json',
        'callbacks' => [
            'http://127.0.0.1:51234/',
            'http://127.0.0.1:51234/callback',
        ],
    ],
    'grok' => [
        'cimd' => '',
        'callbacks' => ['https://grok.com/connectors-oauth-exchange-code/'],
    ],
    'alice' => [
        'cimd' => '',
        'callbacks' => ['https://alice.yandex.ru/plugins/oauth/callback'],
    ],
    'gemini-cli' => [
        'cimd' => '',
        'callbacks' => ['http://localhost:7777/oauth/callback'],
    ],
    'qwen-code' => [
        'cimd' => '',
        'callbacks' => ['http://localhost:7777/oauth/callback'],
    ],
];

$known = OAuthServer::knownCimdDocuments();
foreach ($clients as $id => $client) {
    foreach ($client['callbacks'] as $uri) {
        $assert(OAuthServer::isTrustedRedirectUri($uri), $id . ' callback allowed: ' . $uri);
    }
    $cimd = (string)$client['cimd'];
    if ($cimd === '') {
        continue;
    }
    $host = parse_url($cimd, PHP_URL_HOST);
    $pinned = OAuthServer::isPinnedCimdUrl($cimd);
    $assert(
        $pinned || (is_string($host) && OAuthServer::isTrustedOAuthHost($host)),
        $id . ' CIMD host accepted'
    );
    if (isset($known[$cimd])) {
        foreach ($known[$cimd]['redirect_uris'] as $uri) {
            $assert(OAuthServer::isTrustedRedirectUri((string)$uri), $id . ' pinned CIMD redirect kept: ' . $uri);
        }
    }
}

$assert(OAuthServer::redirectUriAllowed('http://127.0.0.1:9999/callback', ['http://localhost:1455/callback']), 'loopback port may change');
$assert(!OAuthServer::redirectUriAllowed('https://evil.example/callback', ['https://chatgpt.com/connector_platform_oauth_redirect']), 'unregistered https callback rejected');

$negativeCallbacks = [
    'https://evil.example/callback',
    'http://evil.example/callback',
    'https://antigravity.google.evil.example/oauth-callback',
    'https://chatgpt.com.evil.example/connector_platform_oauth_redirect',
    'cursor://evil.example/oauth/callback',
    'cursor://anysphere.cursor-mcp/oauth/callback/extra',
    'github-app://oauth/callback/extra',
    'javascript:alert(1)',
    'http://192.168.0.10/callback',
    'https://alice.yandex.ru.evil.example/plugins/oauth/callback',
];
foreach ($negativeCallbacks as $uri) {
    $assert(!OAuthServer::isTrustedRedirectUri($uri), 'reject callback ' . $uri);
}

$negativeCimd = [
    'https://evil.example/oauth/client.json',
    'http://chatgpt.com/oauth/client.json',
    'https://127.0.0.1/oauth/client.json',
    'https://localhost/oauth/client.json',
    'https://github.com/evil/client-metadata.json',
    'https://gist.githubusercontent.com/evil/client.json',
    'https://raw.githubusercontent.com/evil/client.json',
    'https://nousresearch.github.io.evil.example/client.json',
    'https://chatgpt.com.evil.example/oauth/client.json',
];
foreach ($negativeCimd as $url) {
    $assert(OAuthServer::httpGetJson($url) === null, 'reject CIMD fetch ' . $url);
    $host = parse_url($url, PHP_URL_HOST);
    $assert(
        !OAuthServer::isPinnedCimdUrl($url) && (!is_string($host) || !OAuthServer::isTrustedOAuthHost($host) || str_starts_with($url, 'http://')),
        'CIMD URL not trusted: ' . $url
    );
}

$assert(!OAuthServer::isTrustedOAuthHost('github.com'), 'github.com is not a general CIMD host');
$assert(!OAuthServer::isTrustedOAuthHost('github.io'), 'bare github.io is not a CIMD host');
$assert(!OAuthServer::isTrustedOAuthHost('localhost'), 'localhost is not a CIMD host');
$assert(OAuthServer::isTrustedRedirectUri('http://localhost/callback'), 'loopback stays a redirect, not a CIMD fetch');
$assert(OAuthServer::isTrustedRedirectUri('https://127.0.0.1/callback'), 'https loopback callback stays allowed');

$private = SafeHttp::get('https://127.0.0.1/oauth/client.json', 1024, 3, 0);
$assert(empty($private['ok']), 'SafeHttp rejects loopback CIMD target');
$http = SafeHttp::validateOutboundUrl('http://chatgpt.com/oauth/client.json', true);
$assert(empty($http['ok']), 'SafeHttp rejects plain http CIMD URL');
$userinfo = SafeHttp::validateOutboundUrl('https://user:pass@chatgpt.com/oauth/client.json', true);
$assert(empty($userinfo['ok']), 'SafeHttp rejects CIMD URL with userinfo');
$meta = SafeHttp::validateOutboundUrl('https://169.254.169.254/latest/meta-data', true);
$assert(empty($meta['ok']), 'SafeHttp rejects metadata IP');

if (!$offline) {
    $live = [
        'https://antigravity.google/oauth/client-metadata.json',
        'https://cursor.com/oauth/mcp-client.json',
        'https://vscode.dev/oauth/client-metadata.json',
        'https://github.com/copilot/cli/client-metadata.json',
        'https://nousresearch.github.io/hermes-agent/docs/oauth/client-metadata.json',
    ];
    foreach ($live as $url) {
        $doc = OAuthServer::httpGetJson($url);
        if ($doc === null) {
            $probe = SafeHttp::get($url, 512 * 1024, 8, 3, ['Accept: application/json']);
            $assert(!empty($probe['ok']) || ($probe['error'] ?? '') !== '', 'CIMD fetch attempted: ' . $url);
            echo "SKIP live CIMD body {$url} error=" . ($probe['error'] ?? 'untrusted-or-invalid') . "\n";
            continue;
        }
        $assert(($doc['client_id'] ?? '') === $url, 'live CIMD client_id matches URL: ' . $url);
        $kept = 0;
        foreach (($doc['redirect_uris'] ?? []) as $uri) {
            if (is_string($uri) && OAuthServer::isTrustedRedirectUri($uri)) {
                $kept++;
            }
        }
        $assert($kept > 0, 'live CIMD keeps at least one trusted redirect: ' . $url);
    }
    $redirect = SafeHttp::get('https://github.com/copilot/cli/client-metadata.json', 512 * 1024, 8, 3, ['Accept: application/json']);
    if (!empty($redirect['ok'])) {
        $assert(($redirect['final_url'] ?? '') === 'https://github.com/copilot/cli/client-metadata.json', 'pinned Copilot CIMD does not follow off-document redirect');
    }
}

if ($failed > 0) {
    echo "FAILED ({$failed})\n";
    exit(1);
}
echo "OK\n";
exit(0);
