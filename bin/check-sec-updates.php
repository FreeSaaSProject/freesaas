#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Update integrity (`UpdateTrust`, `UpdateConfig` trust keys, `UpdateOverlay::extractZip` limits, `bin/sign-release.php`):
 * - the signer CLI makes two encrypted keys and a manifest that the instance verifies (end to end);
 * - statuses: ok / tampered (changed or unlisted file) / unsigned / bad_signature / untrusted_key / revoked_key;
 *   files the overlay keeps or skips are not checked;
 * - rotation: a release signed by a trusted key may introduce a new key and revoke another; a key cannot
 *   revoke itself; a revoked key stays refused;
 * - modes: off checks nothing, warn never blocks, enforce refuses before anything is written;
 * - the policy is manageable without a shell (UpdateConfig/AgentOps) and reported by Health;
 * - archive limits stop a zip with too many entries or an oversized file.
 * Uses a temp trust dir, a temp updates.ini and temp archives; nothing under cfg/ or var/ is touched.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";

        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

if (!UpdateTrust::sodiumAvailable()) {
    echo "SKIP libsodium is not available\n";
    exit(0);
}

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/fs-sec-updates-' . bin2hex(random_bytes(4));
mkdir($tmp . '/keys', 0700, true);
mkdir($tmp . '/trust', 0755, true);
$ini = $tmp . '/updates.ini';
UpdateConfig::useIniPath($ini);
UpdateTrust::useTrustDir($tmp . '/trust');

$rm = static function (string $dir) use (&$rm): void {
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $p) {
        if (in_array(basename($p), ['.', '..'], true)) {
            continue;
        }
        is_dir($p) && !is_link($p) ? $rm($p) : @unlink($p);
    }
    @rmdir($dir);
};
$cli = static function (array $args, array $env) use ($root): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($root . '/bin/sign-release.php') . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    $proc = proc_open($cmd, [1 => ['pipe', 'w']], $pipes, null, $env + ['PATH' => (string)getenv('PATH'), 'HOME' => sys_get_temp_dir()]);
    $out = is_resource($proc) ? (string)stream_get_contents($pipes[1]) : '';
    $code = is_resource($proc) ? proc_close($proc) : 1;

    return ['out' => $out, 'code' => $code];
};
$pubOf = static function (string $keyFile): string {
    $d = json_decode((string)file_get_contents($keyFile), true);

    return (string)$d['pub'];
};
$tree = static function (string $dir, array $files): void {
    foreach ($files as $rel => $body) {
        @mkdir(dirname($dir . '/' . $rel), 0755, true);
        file_put_contents($dir . '/' . $rel, $body);
    }
};
$plan = static function (string $dir, array $rels, string $action = 'write'): array {
    $rows = [];
    foreach ($rels as $rel) {
        $rows[] = ['rel' => $rel, 'from' => $dir . '/' . $rel, 'action' => $action];
    }

    return ['files' => $rows];
};
$sign = static function (string $keyFile, string $pass, string $dir, array $extra = []) use ($cli): array {
    return $cli(array_merge(['sign', '--key=' . $keyFile, '--dir=' . $dir], $extra), ['FREESAAS_SIGN_PASSPHRASE' => $pass]);
};

try {
    // --- signer CLI: two keys, encrypted at rest ------------------------------------------------------
    $r = $cli(['keygen', '--dir=' . $tmp . '/keys'], ['FREESAAS_SIGN_PASSPHRASE_PRIMARY' => 'pw-one', 'FREESAAS_SIGN_PASSPHRASE_BACKUP' => 'pw-two']);
    $assert($r['code'] === 0 && is_file($tmp . '/keys/primary.key') && is_file($tmp . '/keys/backup.key'), 'keygen makes a primary and a backup key');
    $assert((fileperms($tmp . '/keys/primary.key') & 0777) === 0600, 'private key file is 0600');
    $assert(!str_contains((string)file_get_contents($tmp . '/keys/primary.key'), 'BEGIN') && str_contains((string)file_get_contents($tmp . '/keys/primary.key'), '"box"'), 'private key is stored encrypted (passphrase box)');
    $again = $cli(['keygen', '--dir=' . $tmp . '/keys'], ['FREESAAS_SIGN_PASSPHRASE_PRIMARY' => 'x', 'FREESAAS_SIGN_PASSPHRASE_BACKUP' => 'x']);
    $assert($again['code'] !== 0, 'keygen refuses to overwrite an existing key');
    $primary = $tmp . '/keys/primary.key';
    $backup = $tmp . '/keys/backup.key';
    $pubP = $pubOf($primary);
    $pubB = $pubOf($backup);
    $idP = UpdateTrust::keyId((string)UpdateTrust::decodeKey($pubP));
    $idB = UpdateTrust::keyId((string)UpdateTrust::decodeKey($pubB));
    $assert($idP !== $idB && strlen($idP) === 16, 'two distinct 16-hex key ids');

    $wrong = $sign($primary, 'nope', $tmp);
    $assert($wrong['code'] !== 0, 'wrong passphrase does not sign');

    // instance trusts the shipped (built-in) primary + backup keys
    file_put_contents($tmp . '/trust/primary.pub', "# primary\n{$pubP}\n");
    file_put_contents($tmp . '/trust/backup.pub', "# backup\n{$pubB}\n");

    $mk = static function (string $name, array $files) use ($tmp, $tree): string {
        $d = $tmp . '/' . $name;
        mkdir($d, 0755, true);
        $tree($d, $files);

        return $d;
    };
    $files = ['VERSION' => "1.0.0\n", 'modules/x/module.json' => '{"id":"x"}', 'app/a.php' => "<?php\n"];
    $rels = array_keys($files);

    // --- verify -------------------------------------------------------------------------------------
    $a1 = $mk('a1', $files);
    $s = $sign($primary, 'pw-one', $a1);
    $assert($s['code'] === 0 && is_file($a1 . '/' . UpdateTrust::MANIFEST) && is_file($a1 . '/' . UpdateTrust::SIG), 'sign writes manifest + signature');
    $v = UpdateTrust::verify($a1, $a1, $plan($a1, $rels)['files']);
    $assert($v['status'] === 'ok' && $v['key_id'] === $idP && $v['checked'] === 3, 'valid signature from a trusted key: ok');
    $vc = $cli(['verify', '--dir=' . $a1, '--pub=' . $pubP], []);
    $assert($vc['code'] === 0, 'CLI verify agrees');

    file_put_contents($a1 . '/app/a.php', "<?php // changed\n");
    $v = UpdateTrust::verify($a1, $a1, $plan($a1, $rels)['files']);
    $assert($v['status'] === 'tampered' && str_contains($v['problems'][0], 'app/a.php'), 'a changed file after signing: tampered');
    $v = UpdateTrust::verify($a1, $a1, $plan($a1, $rels, 'same')['files']);
    $assert($v['status'] === 'ok' && $v['checked'] === 0, 'files the overlay does not write are not checked');
    file_put_contents($a1 . '/app/a.php', "<?php\n");
    $tree($a1, ['app/evil.php' => '<?php evil();']);
    $v = UpdateTrust::verify($a1, $a1, $plan($a1, [...$rels, 'app/evil.php'])['files']);
    $assert($v['status'] === 'tampered' && str_contains(implode(' ', $v['problems']), 'not in manifest: app/evil.php'), 'an extra file the manifest does not list: tampered');

    $a2 = $mk('a2', $files);
    $v = UpdateTrust::verify($a2, $a2, $plan($a2, $rels)['files']);
    $assert($v['status'] === 'unsigned', 'no manifest: unsigned');

    $a3 = $mk('a3', $files);
    $sign($primary, 'pw-one', $a3);
    $sigDoc = json_decode((string)file_get_contents($a3 . '/' . UpdateTrust::SIG), true);
    $sigDoc['sig'] = base64_encode(random_bytes(64));
    file_put_contents($a3 . '/' . UpdateTrust::SIG, json_encode($sigDoc));
    $v = UpdateTrust::verify($a3, $a3, $plan($a3, $rels)['files']);
    $assert($v['status'] === 'bad_signature', 'forged signature: bad_signature');
    $a3b = $mk('a3b', $files);
    $sign($primary, 'pw-one', $a3b);
    file_put_contents($a3b . '/' . UpdateTrust::MANIFEST, str_replace('"format": 1', '"format": 1, "x": 1', (string)file_get_contents($a3b . '/' . UpdateTrust::MANIFEST)));
    $v = UpdateTrust::verify($a3b, $a3b, $plan($a3b, $rels)['files']);
    $assert($v['status'] === 'bad_signature', 'edited manifest no longer matches its signature');

    // untrusted key (a key nobody here trusts)
    $rogueDir = $tmp . '/rogue';
    mkdir($rogueDir);
    $cli(['keygen', '--dir=' . $rogueDir], ['FREESAAS_SIGN_PASSPHRASE_PRIMARY' => 'r1', 'FREESAAS_SIGN_PASSPHRASE_BACKUP' => 'r2']);
    $a4 = $mk('a4', $files);
    $sign($rogueDir . '/primary.key', 'r1', $a4);
    $v = UpdateTrust::verify($a4, $a4, $plan($a4, $rels)['files']);
    $assert($v['status'] === 'untrusted_key', 'signed by an unknown key: untrusted_key');

    // revoked key (instance choice via updates.ini)
    file_put_contents($ini, "[updates]\nrevoked_keys = {$idP}\n");
    $a5 = $mk('a5', $files);
    $sign($primary, 'pw-one', $a5);
    $v = UpdateTrust::verify($a5, $a5, $plan($a5, $rels)['files']);
    $assert($v['status'] === 'revoked_key', 'a revoked key is refused even when built in');
    file_put_contents($ini, "[updates]\n");

    // GitHub-style: manifest at the archive root, payload is a subfolder
    $a6 = $mk('a6', ['modules/x/module.json' => '{"id":"x"}', 'app/a.php' => "<?php\n"]);
    $sign($primary, 'pw-one', $a6);
    $v = UpdateTrust::verify($a6, $a6 . '/modules/x', $plan($a6 . '/modules/x', ['module.json'])['files']);
    $assert($v['status'] === 'ok' && $v['checked'] === 1, 'module payload inside a signed archive verifies against the archive manifest');

    // --- rotation / recovery --------------------------------------------------------------------------
    unlink($tmp . '/trust/primary.pub'); // pretend the primary key was lost: only the backup is trusted
    $newDir = $tmp . '/newkeys';
    mkdir($newDir);
    $cli(['keygen', '--dir=' . $newDir], ['FREESAAS_SIGN_PASSPHRASE_PRIMARY' => 'n1', 'FREESAAS_SIGN_PASSPHRASE_BACKUP' => 'n2']);
    $newKey = $newDir . '/primary.key';
    $pubN = $pubOf($newKey);
    $idN = UpdateTrust::keyId((string)UpdateTrust::decodeKey($pubN));

    $selfRevoke = $sign($backup, 'pw-two', $mk('r0', $files), ['--revoke=' . $idB]);
    $assert($selfRevoke['code'] !== 0, 'the signer CLI refuses to revoke the key it signs with');

    $r1 = $mk('r1', $files);
    $sign($backup, 'pw-two', $r1, ['--introduce=' . $pubN, '--revoke=' . $idP]);
    $plan1 = $plan($r1, $rels);
    $res = UpdateTrust::guard($r1, $r1, $plan1, 'core');
    $assert($res['status'] === 'ok' && $res['key_id'] === $idB, 'release signed by the backup key verifies');
    $assert(isset(UpdateTrust::effectiveKeys()[$idN]) && in_array($idP, UpdateTrust::revokedIds(), true), 'its introduce/revoke are applied: new key trusted, old key revoked');
    $r2 = $mk('r2', $files);
    $sign($newKey, 'n1', $r2);
    $assert(UpdateTrust::verify($r2, $r2, $plan($r2, $rels)['files'])['status'] === 'ok', 'the next release signed with the introduced key verifies');
    $r3 = $mk('r3', $files);
    $sign($primary, 'pw-one', $r3);
    $assert(UpdateTrust::verify($r3, $r3, $plan($r3, $rels)['files'])['status'] === 'revoked_key', 'the lost key stays refused');

    // a forged manifest that revokes its own signer: honoured as "no self-revoke"
    $r4 = $mk('r4', $files);
    $manifest = json_encode(['format' => 1, 'files' => array_map(static fn (string $b): string => hash('sha256', $b), $files), 'revoke' => [$idB]]);
    // sign with the new (trusted) key through the library: construct manually
    $newDoc = json_decode((string)file_get_contents($newKey), true);
    $salt = (string)base64_decode((string)$newDoc['salt']);
    $k = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, 'n1', $salt, (int)$newDoc['ops'], (int)$newDoc['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    $secret = (string)sodium_crypto_secretbox_open((string)base64_decode((string)$newDoc['box']), (string)base64_decode((string)$newDoc['nonce']), $k);
    $tree($r4, $files);
    file_put_contents($r4 . '/' . UpdateTrust::MANIFEST, $manifest);
    file_put_contents($r4 . '/' . UpdateTrust::SIG, json_encode(['alg' => 'ed25519', 'key_id' => $idN, 'sig' => base64_encode(sodium_crypto_sign_detached($manifest, $secret))]));
    $selfRes = UpdateTrust::verify($r4, $r4, $plan($r4, $rels)['files']);
    $r4doc = json_decode($manifest, true);
    $r4doc['revoke'] = [$idN];
    $manifest2 = json_encode($r4doc);
    file_put_contents($r4 . '/' . UpdateTrust::MANIFEST, $manifest2);
    file_put_contents($r4 . '/' . UpdateTrust::SIG, json_encode(['alg' => 'ed25519', 'key_id' => $idN, 'sig' => base64_encode(sodium_crypto_sign_detached($manifest2, $secret))]));
    $selfRes2 = UpdateTrust::verify($r4, $r4, $plan($r4, $rels)['files']);
    $assert($selfRes['status'] === 'ok' && $selfRes['revoke'] === [$idB], 'a signer may revoke another key');
    $assert($selfRes2['status'] === 'ok' && $selfRes2['revoke'] === [], 'a manifest cannot revoke the key that signed it');
    sodium_memzero($secret);

    // --- modes ------------------------------------------------------------------------------------------
    $bad = $mk('m1', $files);
    $sign($backup, 'pw-two', $bad);
    file_put_contents($bad . '/app/a.php', "<?php // tampered\n");
    $unsigned = $mk('m2', $files);
    $good = $mk('m3', $files);
    $sign($backup, 'pw-two', $good);

    file_put_contents($ini, "[updates]\nverify = off\n");
    $g = UpdateTrust::guard($bad, $bad, $plan($bad, $rels), 'core');
    $assert($g['status'] === 'skipped', 'verify=off: nothing is checked, even a tampered archive passes');

    file_put_contents($ini, "[updates]\nverify = warn\n");
    $g = UpdateTrust::guard($bad, $bad, $plan($bad, $rels), 'core');
    $assert($g['status'] === 'tampered' && $g['mode'] === 'warn', 'verify=warn: tampering is reported but does not block');
    $g = UpdateTrust::guard($unsigned, $unsigned, $plan($unsigned, $rels), 'core');
    $assert($g['status'] === 'unsigned', 'verify=warn: an unsigned archive is applied with a recorded warning');
    $assert(UpdateTrust::summary($g)['status'] === 'unsigned', 'summary() carries the status into the applied-version record');

    file_put_contents($ini, "[updates]\nverify = enforce\n");
    foreach (['tampered' => $bad, 'unsigned' => $unsigned] as $what => $dir) {
        $threw = false;
        try {
            UpdateTrust::guard($dir, $dir, $plan($dir, $rels), 'core');
        } catch (RuntimeException $e) {
            $threw = str_contains($e->getMessage(), $what) && str_contains($e->getMessage(), 'Nothing was installed');
        }
        $assert($threw, "verify=enforce: {$what} archive is refused before anything is written");
    }
    $g = UpdateTrust::guard($good, $good, $plan($good, $rels), 'core');
    $assert($g['status'] === 'ok', 'verify=enforce: a validly signed archive passes');

    file_put_contents($ini, "[updates]\nverify = bogus\n");
    $assert(UpdateConfig::verifyMode() === 'warn', 'an unknown mode falls back to warn');

    // --- management without a shell ---------------------------------------------------------------------
    file_put_contents($ini, "[updates]\nverify = warn\n");
    $st = AgentOps::updateTrust();
    $assert($st['ok'] && $st['trust']['mode'] === 'warn' && $st['trust']['sodium'] === true && !str_contains(json_encode($st), $pubB), 'AgentOps::updateTrust reports the policy without key material');
    $set = AgentOps::updateTrust(['verify' => 'enforce']);
    $assert($set['ok'] && UpdateConfig::verifyMode() === 'enforce', 'the mode can be changed over HTTP/UI path');
    $badMode = AgentOps::updateTrust(['verify' => 'nonsense']);
    $assert(!$badMode['ok'] && $badMode['http'] === 400, 'an invalid mode is rejected');
    $badKey = AgentOps::updateTrust(['add_key' => 'not-a-key']);
    $assert(!$badKey['ok'] && $badKey['http'] === 400, 'a malformed public key is rejected');
    $extra = UpdateTrust::keyId((string)UpdateTrust::decodeKey($pubOf($rogueDir . '/primary.key')));
    $added = AgentOps::updateTrust(['add_key' => $pubOf($rogueDir . '/primary.key')]);
    $ids = array_column($added['trust']['keys'], 'id');
    $assert($added['ok'] && in_array($extra, $ids, true), 'add_key trusts a new public key (listed by id only)');
    $removed = AgentOps::updateTrust(['remove_key' => $extra]);
    $assert($removed['ok'] && !in_array($extra, array_column(array_filter($removed['trust']['keys'], static fn (array $k): bool => !$k['revoked']), 'id'), true), 'remove_key withdraws trust');
    $assert(str_contains((string)file_get_contents($ini), 'verify = enforce'), 'policy persists in updates.ini');

    // --- Health ----------------------------------------------------------------------------------------
    $h = Health::updateTrustStatus();
    $assert(in_array($h['status'], ['ok', 'fail'], true) && isset($h['meta']['mode']), 'Health reports the update signature policy');
    file_put_contents($ini, "[updates]\nverify = off\n");
    $assert(Health::updateTrustStatus()['status'] === 'ok', 'Health: verify=off is an instance choice, not a failure');
    foreach (glob($tmp . '/trust/*.pub') ?: [] as $f) {
        unlink($f);
    }
    unlink($tmp . '/trust/trust.json');
    file_put_contents($ini, "[updates]\nverify = enforce\n");
    $assert(Health::updateTrustStatus()['status'] === 'fail', 'Health: enforce without any trusted key fails (every update would be refused)');

    // --- archive limits ---------------------------------------------------------------------------------
    file_put_contents($ini, "[updates]\nmax_files = 100\nmax_file_mb = 1\n");
    $lim = UpdateConfig::archiveLimits();
    $assert($lim['files'] === 100 && $lim['file'] === 1048576, 'limits come from updates.ini');
    $zipMany = $tmp . '/many.zip';
    $z = new ZipArchive();
    $z->open($zipMany, ZipArchive::CREATE);
    for ($i = 0; $i < 101; $i++) {
        $z->addFromString("f{$i}.txt", 'x');
    }
    $z->close();
    $threw = false;
    try {
        UpdateOverlay::extractZip($zipMany, $tmp . '/out1');
    } catch (RuntimeException $e) {
        $threw = str_contains($e->getMessage(), 'too many entries');
    }
    $assert($threw, 'a zip with too many entries is refused');
    $zipBig = $tmp . '/big.zip';
    $z = new ZipArchive();
    $z->open($zipBig, ZipArchive::CREATE);
    $z->addFromString('big.bin', str_repeat("\0", 2 * 1048576));
    $z->close();
    $threw = false;
    try {
        UpdateOverlay::extractZip($zipBig, $tmp . '/out2');
    } catch (RuntimeException $e) {
        $threw = str_contains($e->getMessage(), 'too large');
    }
    $assert($threw, 'a zip entry above the per-file limit is refused');
    $zipOk = $tmp . '/ok.zip';
    $z = new ZipArchive();
    $z->open($zipOk, ZipArchive::CREATE);
    $z->addFromString('a/b.txt', 'hello');
    $z->close();
    UpdateOverlay::extractZip($zipOk, $tmp . '/out3');
    $assert(is_file($tmp . '/out3/a/b.txt'), 'a normal zip still extracts');
    $assert(UpdateOverlay::isDenied(UpdateTrust::MANIFEST) && UpdateOverlay::isDenied('modules/x/' . UpdateTrust::SIG), 'the manifest and signature are never copied into the install');

    // --- wiring ------------------------------------------------------------------------------------------
    $apply = (string)file_get_contents($root . '/app/Update/UpdateApply.php');
    $assert(substr_count($apply, 'UpdateTrust::guard(') >= 2, 'both apply paths (sync and progressive job) run the signature guard');
    $http = (string)file_get_contents($root . '/app/agent_http.php');
    $assert(str_contains($http, '/agent/update/trust') && str_contains($http, '/agent/secrets/seal'), 'HTTP twins exist for trust and secrets (shared hosting has no shell)');
    $gi = (string)file_get_contents($root . '/.gitignore');
    $assert(!str_contains($gi, 'app/Update/trust'), 'trust/*.pub public keys are tracked (not gitignored)');
} finally {
    UpdateConfig::useIniPath(null);
    UpdateTrust::useTrustDir(null);
    $rm($tmp);
}

echo $failed === 0 ? "\nAll sec-updates checks passed\n" : "\n{$failed} check(s) FAILED\n";
exit($failed === 0 ? 0 : 1);
