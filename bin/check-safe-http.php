#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Unit-style SSRF guard checks for SafeHttp (no network required for rejects).
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!is_dir(dirname(__DIR__) . '/modules/llm')) {
    echo "SKIP modules/llm is not on disk\n";
    exit(0);
}
require_once dirname(__DIR__) . '/modules/llm/lib/OAuthServer.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";
        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

$assert(!SafeHttp::validateOutboundUrl('http://example.com/x')['ok'], 'reject http');
$assert(!SafeHttp::validateOutboundUrl('https://localhost/x')['ok'], 'reject localhost');
$assert(!SafeHttp::validateOutboundUrl('https://127.0.0.1/x')['ok'], 'reject 127.0.0.1');
$assert(!SafeHttp::validateOutboundUrl('https://[::1]/x')['ok'], 'reject ::1');
$assert(!SafeHttp::validateOutboundUrl('https://192.168.1.1/x')['ok'], 'reject RFC1918');
$assert(!SafeHttp::validateOutboundUrl('https://10.0.0.1/x')['ok'], 'reject 10/8');
$assert(!SafeHttp::validateOutboundUrl('https://169.254.169.254/latest')['ok'], 'reject link-local metadata');
$assert(!SafeHttp::validateOutboundUrl('file:///etc/passwd')['ok'], 'reject file scheme');
$assert(SafeHttp::isPublicIp('8.8.8.8'), '8.8.8.8 public');
$assert(!SafeHttp::isPublicIp('127.0.0.1'), '127 not public');

// Opt-in LAN hatch (on-premise 1C / local model server). Default stays strict.
$assert(!SafeHttp::validateOutboundUrl('https://192.168.1.10/1c')['ok'], 'LAN denied by default');
$assert(SafeHttp::validateOutboundUrl('https://192.168.1.10/1c', true, true)['ok'], 'LAN allowed with allowPrivate');
$assert(SafeHttp::validateOutboundUrl('https://10.0.0.5/1c', true, true)['ok'], '10/8 allowed with allowPrivate');
$assert(SafeHttp::validateOutboundUrl('https://127.0.0.1:11434/v1', true, true)['ok'], 'loopback allowed with allowPrivate');
$assert(!SafeHttp::validateOutboundUrl('https://169.254.169.254/latest', true, true)['ok'], 'metadata still denied with allowPrivate');
$assert(!SafeHttp::validateOutboundUrl('http://192.168.1.10/1c', true, true)['ok'], 'plain http still denied with allowPrivate');
$assert(!SafeHttp::validateOutboundUrl('https://user:pw@192.168.1.10/1c', true, true)['ok'], 'userinfo still denied with allowPrivate');
$assert(!SafeHttp::validateOutboundUrl('https://metadata.google.internal/x', true, true)['ok'], 'metadata alias still denied with allowPrivate');
$assert(!SafeHttp::isPrivateLanIp('169.254.169.254'), 'link-local not a LAN target');
$assert(!SafeHttp::isPrivateLanIp('8.8.8.8'), 'public ip not a LAN target');
$assert(SafeHttp::isPrivateLanIp('192.168.1.10'), 'RFC1918 is a LAN target');
$lp = SafeHttp::validateOutboundUrl('https://127.0.0.1:11434/v1', true, true);
$assert($lp['ok'] && ($lp['ip'] ?? '') === '127.0.0.1', 'LAN target still resolves ip for CURLOPT_RESOLVE pin');

// validateOutboundUrl exposes port for CURLOPT_RESOLVE pin (anti DNS rebinding).
$v = SafeHttp::validateOutboundUrl('https://example.com/x');
if ($v['ok']) {
    $assert(($v['port'] ?? 0) === 443, 'https default port 443 for pin');
    $assert(($v['ip'] ?? '') !== '', 'public ip for pin');
} else {
    // Offline / DNS blocked environments — still require shape when ok.
    $assert(array_key_exists('port', $v), 'validate result includes port key');
}
$src = (string)file_get_contents(dirname(__DIR__) . '/app/SafeHttp.php');
$assert(strpos($src, 'CURLOPT_RESOLVE') !== false, 'CURLOPT_RESOLVE pin present');
$assert(strpos($src, 'CURLOPT_WRITEFUNCTION') !== false, 'streaming WRITEFUNCTION size cap');

// Trusted OAuth hosts must not treat loopback as CIMD fetch target.
$assert(!OAuthServer::isTrustedOAuthHost('localhost'), 'OAuth CIMD host rejects localhost');
$assert(!OAuthServer::isTrustedOAuthHost('127.0.0.1'), 'OAuth CIMD host rejects 127.0.0.1');
$assert(OAuthServer::isTrustedRedirectUri('http://127.0.0.1/callback'), 'loopback redirect uri still ok');
$assert(OAuthServer::isTrustedOAuthHost('chatgpt.com'), 'chatgpt.com trusted for CIMD');
$assert(OAuthServer::isTrustedOAuthHost('antigravity.google'), 'antigravity.google trusted for CIMD');
$assert(OAuthServer::isTrustedRedirectUri('https://antigravity.google/oauth-callback'), 'Antigravity local callback allowed');
$assert(OAuthServer::isTrustedRedirectUri('https://antigravity.google.com/oauth/callback'), 'Antigravity remote callback allowed');
$assert(!OAuthServer::isTrustedOAuthHost('antigravity.google.com'), 'Antigravity remote host is redirect-only');
$assert(OAuthServer::isTrustedOAuthHost('cursor.com'), 'cursor.com trusted for CIMD');
$assert(OAuthServer::isTrustedRedirectUri('https://www.cursor.com/agents/mcp/oauth/callback'), 'Cursor web callback allowed');
$assert(OAuthServer::isTrustedRedirectUri('cursor://anysphere.cursor-mcp/oauth/callback'), 'Cursor native callback allowed');
$assert(!OAuthServer::isTrustedRedirectUri('cursor://evil.example/oauth/callback'), 'unknown cursor scheme rejected');
$assert(OAuthServer::isTrustedOAuthHost('vscode.dev'), 'vscode.dev trusted for CIMD');
$assert(OAuthServer::isTrustedRedirectUri('https://vscode.dev/redirect'), 'VS Code web callback allowed');
$assert(OAuthServer::isTrustedOAuthHost('nousresearch.github.io'), 'Hermes CIMD host trusted');
$assert(!OAuthServer::isTrustedOAuthHost('github.io'), 'bare github.io is not a CIMD host');
$assert(!OAuthServer::isTrustedOAuthHost('github.com'), 'github.com is not a general CIMD host');
$assert(OAuthServer::isPinnedCimdUrl('https://github.com/copilot/cli/client-metadata.json'), 'Copilot CLI CIMD is pinned');
$assert(OAuthServer::isTrustedRedirectUri('github-app://oauth/callback'), 'Copilot desktop callback allowed');
$assert(OAuthServer::isTrustedRedirectUri('https://alice.yandex.ru/plugins/oauth/callback'), 'Alice callback still allowed');
$assert(!OAuthServer::isTrustedRedirectUri('https://evil.example/callback'), 'unknown https callback rejected');

if ($failed > 0) {
    echo "FAILED ({$failed})\n";
    exit(1);
}
echo "OK\n";
exit(0);
