#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!is_dir(dirname(__DIR__) . "/modules/llm")) {
    echo "SKIP modules/llm is not on disk\n";
    exit(0);
}
require_once dirname(__DIR__) . '/app/bootstrap.php';
if (!ModuleManager::isEnabled('llm')) {
    echo "SKIP llm disabled\n";
    exit(0);
}

/**
 * Which AI agents may connect over OAuth/MCP (`OAuthAgentPolicy`, [llm] oauth_agents_allowed).
 * - every host / pinned CIMD document / native callback trusted by OAuthServer belongs to a profile
 *   (a new vendor cannot be trusted without getting an on/off switch);
 * - classification of CIMD, DCR and manual clients;
 * - the gate: default allows all, selection denies the rest, manual clients stay governed by their flag;
 * - enforcement at the bearer level and revocation of live grants when an agent is switched off;
 * - denial is published once per client/stage as `llm.oauth.client_denied`.
 * Config is a temp file (restored in finally); DB writes are rolled back.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
foreach (['OAuthServer', 'OAuthClientsRepository', 'OAuthTokensRepository', 'OAuthAgentPolicy', 'BearerAuth'] as $lib) {
    require_once dirname(__DIR__) . '/modules/llm/lib/' . $lib . '.php';
}

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";

        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

// 1. Coverage: nothing trusted by the OAuth server may be outside the profile catalog.
$missing = [];
foreach (array_merge(OAuthServer::trustedCimdHosts(), OAuthServer::trustedRedirectOnlyHosts()) as $h) {
    if (OAuthAgentPolicy::uriProfile('https://' . $h . '/x') === '') {
        $missing[] = 'host ' . $h;
    }
}
foreach (array_keys(OAuthServer::knownCimdDocuments()) as $u) {
    if (OAuthAgentPolicy::clientIdProfile($u) === '') {
        $missing[] = 'cimd ' . $u;
    }
}
foreach (OAuthServer::trustedNativeRedirectUris() as $n) {
    if (OAuthAgentPolicy::uriProfile($n) === '') {
        $missing[] = 'native ' . $n;
    }
}
$assert($missing === [], 'every trusted host / CIMD document / native callback has a profile' . ($missing ? ' (missing: ' . implode(', ', $missing) . ')' : ''));
$assert(OAuthAgentPolicy::uriProfile('http://127.0.0.1:8787/callback') === OAuthAgentPolicy::LOCAL, 'loopback callback is the local_app profile');
$assert(OAuthAgentPolicy::uriProfile('https://evil.example/cb') === '', 'unknown host belongs to no profile');
$assert(OAuthAgentPolicy::uriProfile('https://claude.ai.evil.example/cb') === '', 'suffix match is not a substring match');

// 2. Classification.
$chatgpt = ['client_id' => 'https://chatgpt.com/oauth/client.json', 'name' => 'ChatGPT', 'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect']];
$cursor = ['client_id' => 'https://cursor.com/oauth/mcp-client.json', 'name' => 'Cursor', 'redirect_uris' => ['https://grok.com/connectors-oauth-exchange-code/', 'http://localhost:8787/callback']];
$dcrClaude = ['client_id' => 'fs_dcr_aaaa', 'name' => 'x', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']];
$dcrMixed = ['client_id' => 'fs_dcr_bbbb', 'name' => 'x', 'redirect_uris' => ['https://claude.ai/cb', 'https://evil.example/cb']];
$dcrLocal = ['client_id' => 'fs_dcr_cccc', 'name' => 'x', 'redirect_uris' => ['http://127.0.0.1:9000/cb']];
$manual = ['client_id' => 'fs_0123456789abcdef', 'name' => 'Custom GPT', 'redirect_uris' => ['https://anything.example/cb']];
$assert(OAuthAgentPolicy::classify($chatgpt) === ['chatgpt'], 'pinned CIMD client is classified by its document');
$assert(OAuthAgentPolicy::classify($cursor) === ['cursor'], 'pinned CIMD client is not widened by its own redirect list');
$assert(OAuthAgentPolicy::classify($dcrClaude) === ['claude'], 'DCR client is classified by redirect host');
$assert(OAuthAgentPolicy::classify($dcrLocal) === [OAuthAgentPolicy::LOCAL], 'DCR client with a loopback callback is local_app');
$assert(OAuthAgentPolicy::classify($manual) === [OAuthAgentPolicy::MANUAL], 'staff-created client is manual');

// 3. Policy and gate (temp config).
$realCfg = Config::path();
$tmp = sys_get_temp_dir() . '/fs-sec-agents-' . bin2hex(random_bytes(4));
mkdir($tmp . '/modules', 0755, true);
$cfg = static function (string $llm) use ($tmp): void {
    @unlink($tmp . '/modules/llm.ini'); // Config::set() may have written the module file
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n[llm]\n" . $llm . "\n");
    Config::load($tmp . '/config.ini');
};

$denied = [];
$pdo = Database::pdo();
$pdo->beginTransaction();
try {
    EventBus::without(['llm.oauth.client_denied', 'llm.bearer.validate', 'llm.bearer.resolve'], static function () use (&$denied, $assert, $cfg, $chatgpt, $cursor, $dcrClaude, $dcrMixed, $dcrLocal, $manual): void {
        EventBus::on('llm.oauth.client_denied', static function ($p) use (&$denied) {
            $denied[] = $p;

            return $p;
        });

        $cfg('');
        $assert(OAuthAgentPolicy::allowed() === null && !OAuthAgentPolicy::restricted(), 'absent key = every agent allowed (legacy)');
        $assert(OAuthAgentPolicy::gate($chatgpt, 'authorize') && OAuthAgentPolicy::gate($dcrMixed, 'authorize'), 'default: gate lets everything through');

        $cfg('oauth_agents_allowed=*');
        $assert(OAuthAgentPolicy::allowed() === null, '"*" = every agent allowed');

        $cfg('oauth_agents_allowed=none');
        $assert(OAuthAgentPolicy::allowed() === [], '"none" = nobody');
        $assert(!OAuthAgentPolicy::gate($chatgpt, 'authorize'), 'none: ChatGPT is denied');
        $assert(OAuthAgentPolicy::gate($manual, 'authorize'), 'none: a manual client is still governed by its own flag only');

        $cfg('oauth_agents_allowed=claude, cursor ,bogus');
        $assert(OAuthAgentPolicy::allowed() === ['claude', 'cursor'], 'list is parsed; unknown ids are dropped');
        $assert(OAuthAgentPolicy::gate($dcrClaude, 'authorize'), 'list: allowed DCR agent passes');
        $assert(OAuthAgentPolicy::gate($cursor, 'authorize'), 'list: allowed CIMD agent passes');
        $assert(!OAuthAgentPolicy::gate($chatgpt, 'token'), 'list: agent outside the list is denied');
        $assert(!OAuthAgentPolicy::gate($dcrMixed, 'register'), 'list: one foreign redirect denies the whole client');
        $assert(!OAuthAgentPolicy::gate($dcrLocal, 'register'), 'list: local_app is a separate switch and is off');
        $assert(!OAuthAgentPolicy::gate(['client_id' => 'https://new-vendor.example/c.json', 'name' => 'x', 'redirect_uris' => ['https://new-vendor.example/cb']], 'authorize'), 'list: unknown CIMD vendor is denied (unclassified)');

        $cfg('oauth_agents_allowed=claude,local_app');
        $assert(OAuthAgentPolicy::gate($dcrLocal, 'authorize'), 'local_app switched on: loopback DCR client passes');

        // save() round-trip writes the config file.
        $cfg('');
        OAuthAgentPolicy::save(['chatgpt', 'bogus', 'chatgpt']);
        $assert(Config::get('llm', 'oauth_agents_allowed') === 'chatgpt', 'save(): ids are normalised and stored');
        OAuthAgentPolicy::save([]);
        $assert(OAuthAgentPolicy::allowed() === [], 'save([]) = nobody');
        OAuthAgentPolicy::save(null);
        $assert(OAuthAgentPolicy::allowed() === null, 'save(null) = everybody');
    });

    $assert(count($denied) >= 3, 'denials are published as llm.oauth.client_denied');
    $assert(($denied[0]['stage'] ?? '') !== '' && ($denied[0]['client_id'] ?? '') !== '' && ($denied[0]['reason'] ?? '') !== '', 'event carries client, stage and reason');
    $before = count($denied);
    EventBus::without(['llm.oauth.client_denied'], static function () use (&$denied, $cfg, $chatgpt): void {
        EventBus::on('llm.oauth.client_denied', static function ($p) use (&$denied) {
            $denied[] = $p;

            return $p;
        });
        $cfg('oauth_agents_allowed=none');
        $probe = $chatgpt;
        $probe['client_id'] = 'https://chatgpt.com/oauth/client.json#' . bin2hex(random_bytes(4));
        OAuthAgentPolicy::gate($probe, 'bearer');
        OAuthAgentPolicy::gate($probe, 'bearer');
    });
    $assert(count($denied) - $before === 1, 'a retrying agent is journaled once per client/stage (throttle)');

    // 4. Bearer enforcement + revocation (needs the OAuth tables).
    if (OAuthClientsRepository::tableReady() && OAuthTokensRepository::tokensReady()) {
        $cid = 'fs_dcr_' . bin2hex(random_bytes(6));
        OAuthClientsRepository::upsertExternal($cid, 'Sec agents', ['https://claude.ai/api/mcp/auth_callback'], OAuthServer::SCOPE_READ, true);
        $tok = OAuthTokensRepository::issueTokens($cid, 1, OAuthServer::SCOPE_READ);
        $assert(is_array($tok), 'test grant issued');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)($tok['access_token'] ?? '');
        $manualId = 'fs_' . bin2hex(random_bytes(8));
        $m = OAuthClientsRepository::upsertExternal($manualId, 'Manual', ['https://manual.example/cb'], OAuthServer::SCOPE_READ, true);
        $mTok = OAuthTokensRepository::issueTokens($manualId, 1, OAuthServer::SCOPE_READ);

        EventBus::without(['llm.oauth.client_denied', 'llm.bearer.validate', 'llm.bearer.resolve'], static function () use ($assert, $cfg, $tok, $mTok, $cid): void {
            $cfg('oauth_agents_allowed=claude');
            $assert((BearerAuth::resolve()['client_id'] ?? '') === $cid, 'bearer: allowed agent resolves');

            $cfg('oauth_agents_allowed=cursor');
            $assert(BearerAuth::resolve() === null, 'bearer: existing token of a now-disallowed agent stops working at once');
            $revoked = OAuthAgentPolicy::revokeDisallowed();
            $assert($revoked >= 1, 'revokeDisallowed() revokes the live grants of disallowed agents');
            $cfg('oauth_agents_allowed=claude');
            $assert(BearerAuth::resolve() === null, 'revoked grant stays dead after the agent is allowed again');

            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)($mTok['access_token'] ?? '');
            $cfg('oauth_agents_allowed=none');
            $assert((BearerAuth::resolve()['client_id'] ?? '') !== '', 'bearer: manual client keeps working under "none"');
            $assert(OAuthAgentPolicy::revokeDisallowed() === 0, 'revokeDisallowed() leaves manual clients alone');
        });
        unset($_SERVER['HTTP_AUTHORIZATION']);

        $cfg('oauth_agents_allowed=claude');
        $mx = OAuthAgentPolicy::matrix();
        $row = array_values(array_filter($mx, static fn (array $r): bool => $r['id'] === 'claude'))[0] ?? [];
        $assert(!empty($row['allowed']) && ($row['clients'] ?? 0) >= 1, 'matrix: allowed flag and client count');
        $assert(count($mx) === count(OAuthAgentPolicy::profileIds()), 'matrix: one row per profile');
    } else {
        echo "SKIP oauth tables not migrated (bearer/revocation checks)\n";
    }
} finally {
    $pdo->rollBack();
    if ($realCfg !== '') {
        Config::load($realCfg);
    }
    @unlink($tmp . '/config.ini');
    @unlink($tmp . '/modules/llm.ini');
    @rmdir($tmp . '/modules');
    @rmdir($tmp);
    foreach (glob(base_path('var/llm') . '/oauth-denied-*') ?: [] as $f) {
        @unlink($f);
    }
}

// 5. Source guards: the gate is on every enforcement point.
$root = dirname(__DIR__);
foreach ([
    'modules/llm/pages/oauth_authorize.php' => "gate(\$client, 'authorize')",
    'modules/llm/pages/oauth_token.php' => "gate(\$client, 'token')",
    'modules/llm/lib/BearerAuth.php' => "gate(\$client, 'bearer')",
    'modules/llm/pages/oauth_register.php' => "'register')",
] as $file => $needle) {
    $assert(str_contains((string)file_get_contents($root . '/' . $file), 'OAuthAgentPolicy::' . $needle) || str_contains((string)file_get_contents($root . '/' . $file), $needle), "agent gate present in {$file}");
}

echo $failed === 0 ? "\nAll checks passed.\n" : "\n{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
