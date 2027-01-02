#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!is_dir(dirname(__DIR__) . "/modules/llm")) {
    echo "SKIP modules/llm is not on disk\n";
    exit(0);
}

/**
 * Security regressions for OAuth/MCP clients.
 * - A CIMD/DCR client disabled by an admin must stay disabled after the next
 *   metadata refresh (resolveCimdClient -> upsertExternal).
 * All writes run inside a transaction that is rolled back.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/modules/llm/lib/OAuthServer.php';
require_once dirname(__DIR__) . '/modules/llm/lib/OAuthClientsRepository.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";
        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

if (!OAuthClientsRepository::tableReady()) {
    echo "SKIP oauth tables not migrated\n";
    exit(0);
}

$pdo = Database::pdo();
$pdo->beginTransaction();
try {
    $cid = 'https://sec-check.invalid/oauth/client-' . bin2hex(random_bytes(4)) . '.json';
    $uris = ['https://claude.ai/api/mcp/auth_callback'];
    $scopes = OAuthServer::SCOPE_READ;

    $r1 = OAuthClientsRepository::upsertExternal($cid, 'Sec check', $uris, $scopes, true);
    $assert($r1['ok'], 'upsertExternal creates a client');
    $row = OAuthClientsRepository::findByClientId($cid);
    $assert($row !== null && !empty($row['enabled']), 'new external client is enabled');

    $id = (int)($row['id'] ?? 0);
    $u = OAuthClientsRepository::update($id, 'Sec check', $uris, $scopes, false);
    $assert($u['ok'], 'admin can disable the client');
    $row = OAuthClientsRepository::findByClientId($cid);
    $assert($row !== null && empty($row['enabled']), 'client is disabled after admin action');

    // Simulates the CIMD refresh that runs on every /oauth/authorize and /oauth/token.
    OAuthClientsRepository::upsertExternal($cid, 'Sec check renamed', $uris, $scopes, true);
    $row = OAuthClientsRepository::findByClientId($cid);
    $assert($row !== null && empty($row['enabled']), 'metadata refresh does not re-enable a disabled client');
    $assert($row !== null && (string)$row['name'] === 'Sec check renamed', 'metadata refresh still updates name');

    // Anonymous DCR: per-IP budget and total client cap.
    $ip = '203.0.113.' . random_int(1, 254) . '-sec-check';
    $t0 = 1_800_000_000;
    OAuthServer::dcrClearRate($ip);
    $allowed = 0;
    for ($i = 0; $i < OAuthServer::DCR_MAX_PER_IP + 3; $i++) {
        if (OAuthServer::dcrRateAllow($ip, $t0 + $i)) {
            $allowed++;
        }
    }
    $assert($allowed === OAuthServer::DCR_MAX_PER_IP, 'DCR: exactly the per-IP budget is allowed');
    $assert(!OAuthServer::dcrRateAllow($ip, $t0 + 60), 'DCR: over budget is refused');
    $assert(OAuthServer::dcrRateAllow($ip, $t0 + OAuthServer::DCR_WINDOW + 100), 'DCR: budget resets after the window');
    OAuthServer::dcrClearRate($ip);

    $before = OAuthClientsRepository::countDynamic();
    OAuthClientsRepository::upsertExternal('fs_dcr_' . bin2hex(random_bytes(6)), 'Dyn', $uris, $scopes, true);
    $assert(OAuthClientsRepository::countDynamic() === $before + 1, 'DCR: countDynamic counts fs_dcr_* clients only');
    OAuthClientsRepository::upsertExternal('https://sec-check.invalid/other-' . bin2hex(random_bytes(4)), 'Cimd', $uris, $scopes, true);
    $assert(OAuthClientsRepository::countDynamic() === $before + 1, 'DCR: CIMD clients are not counted');
    $assert(OAuthServer::dcrMaxClients() >= 1, 'DCR: cap is positive');

    // Grants die with the user's epoch bump (opt-in via app.oauth_revoke_on_epoch).
    if (OAuthTokensRepository::tokensReady()) {
        $uid = 987654; // synthetic user id, rolled back
        $tok = OAuthTokensRepository::issueTokens($cid, $uid, $scopes);
        $assert($tok !== null && OAuthTokensRepository::findAccess((string)$tok['access_token']) !== null, 'issued token is valid');
        $n = OAuthTokensRepository::revokeAllForUser($uid);
        $assert($n === 1, 'revokeAllForUser revokes the live grant');
        $assert(OAuthTokensRepository::findAccess((string)$tok['access_token']) === null, 'revoked access token no longer resolves');
        $other = OAuthTokensRepository::issueTokens($cid, $uid + 1, $scopes);
        OAuthTokensRepository::revokeAllForUser($uid);
        $assert($other !== null && OAuthTokensRepository::findAccess((string)$other['access_token']) !== null, 'other user grants untouched');
    }
    // Refresh-token reuse: an already exchanged refresh token is replayed.
    if (OAuthTokensRepository::tokensReady() && Database::columnExists('base_oauth_tokens', 'ROTATED_AT')) {
        $realCfg = Config::path();
        $tmpCfg = sys_get_temp_dir() . '/fs-sec-oauth-' . bin2hex(random_bytes(4)) . '.ini';
        $mode = static function (string $m) use ($tmpCfg): void {
            file_put_contents($tmpCfg, "[app]\nname=t\n[llm]\n" . ($m === '' ? '' : "oauth_refresh_reuse={$m}\n"));
            Config::load($tmpCfg);
        };
        $events = [];
        $age = static function (string $refresh, int $sec) use ($pdo): void {
            $st = $pdo->prepare('UPDATE base_oauth_tokens SET ROTATED_AT = ? WHERE REFRESH_TOKEN_HASH = ?');
            $st->execute([time() - $sec, OAuthServer::hashSecret($refresh)]);
        };
        try {
            EventBus::without(['llm.oauth.refresh_reused'], static function () use (&$events, $assert, $mode, $age, $cid, $scopes): void {
                EventBus::on('llm.oauth.refresh_reused', static function ($p) use (&$events) {
                    $events[] = $p;

                    return $p;
                });
                $uid = 987700;
                $fresh = static function () use ($cid, $uid, $scopes): array {
                    $t1 = OAuthTokensRepository::issueTokens($cid, $uid, $scopes);
                    $t2 = OAuthTokensRepository::refresh((string)$t1['refresh_token'], $cid);

                    return [$t1, $t2];
                };

                $mode('');
                $assert(OAuthTokensRepository::reuseMode() === 'log', 'reuse: default mode is log');
                [$t1, $t2] = $fresh();
                $assert(is_array($t2) && $t2['refresh_token'] !== $t1['refresh_token'], 'refresh rotates the pair');
                $events = [];
                $assert(OAuthTokensRepository::refresh((string)$t1['refresh_token'], $cid) === null, 'replayed refresh token is refused');
                $assert(count($events) === 1 && $events[0]['late'] === 0 && $events[0]['revoked'] === 0, 'reuse (log, within grace): reported as retry, nothing revoked');
                $assert(OAuthTokensRepository::findAccess((string)$t2['access_token']) !== null, 'reuse (log): the current pair is untouched');
                $age((string)$t1['refresh_token'], 60);
                $events = [];
                OAuthTokensRepository::refresh((string)$t1['refresh_token'], $cid);
                $assert(count($events) === 1 && $events[0]['late'] === 1 && $events[0]['revoked'] === 0, 'reuse (log, late): reported as late, still nothing revoked');

                $mode('revoke');
                $events = [];
                $age((string)$t1['refresh_token'], 3);
                OAuthTokensRepository::refresh((string)$t1['refresh_token'], $cid);
                $assert(OAuthTokensRepository::findAccess((string)$t2['access_token']) !== null, 'reuse (revoke, within grace): benign retry keeps the grant');
                $age((string)$t1['refresh_token'], 60);
                $events = [];
                OAuthTokensRepository::refresh((string)$t1['refresh_token'], $cid);
                $assert(OAuthTokensRepository::findAccess((string)$t2['access_token']) === null, 'reuse (revoke, late): the whole grant is revoked');
                $assert(count($events) === 1 && $events[0]['revoked'] >= 1, 'reuse (revoke, late): revocation is reported');

                $mode('off');
                [$t1, $t2] = $fresh();
                $age((string)$t1['refresh_token'], 60);
                $events = [];
                OAuthTokensRepository::refresh((string)$t1['refresh_token'], $cid);
                $assert($events === [] && OAuthTokensRepository::findAccess((string)$t2['access_token']) !== null, 'reuse (off): nothing reported, nothing revoked');

                $mode('revoke');
                $t3 = OAuthTokensRepository::issueTokens($cid, $uid + 5, $scopes);
                OAuthTokensRepository::revokeAccess((string)$t3['refresh_token']);
                $events = [];
                $assert(OAuthTokensRepository::refresh((string)$t3['refresh_token'], $cid) === null && $events === [], 'an explicitly revoked token is not a "reuse"');
            });
        } finally {
            if ($realCfg !== '') {
                Config::load($realCfg);
            }
            @unlink($tmpCfg);
        }
    }
    $authSrc = (string)file_get_contents(dirname(__DIR__) . '/app/Auth.php');
    $assert(str_contains($authSrc, "'core.auth.epoch_bumped'"), 'bumpAuthEpoch emits core.auth.epoch_bumped');

    $page = (string)file_get_contents(dirname(__DIR__) . '/modules/llm/pages/oauth_register.php');
    $assert(
        str_contains($page, 'dcrRateAllow(') && str_contains($page, 'countDynamic()') && str_contains($page, 'dcrEnabled()'),
        'DCR endpoint wires switch + rate limit + client cap'
    );
} finally {
    $pdo->rollBack();
}

exit($failed > 0 ? 1 : 0);
