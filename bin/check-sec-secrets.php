#!/usr/bin/env php
<?php
declare(strict_types=1);

if (!is_dir(dirname(__DIR__) . "/modules/security")) {
    echo "SKIP modules/security is not on disk\n";
    exit(0);
}

/**
 * At-rest sealing of stored credentials (`Secrets`, `Config`, `SecretsSweep`):
 * - envelope round trip; plaintext passes through unchanged (backward compatible);
 * - the context is bound: a value moved to another field does not open; tampering does not open;
 * - a sealed value that cannot be opened reads as '' (never as the blob) and is reported;
 * - the key file is created 0600, never overwritten, and a different key is detected;
 * - ini: `app.secrets_encrypt=1` seals credential-looking keys on Config::set, reloads transparently,
 *   `sealKey` converts both ways, `connect`/`salts`/`modules` are never touched;
 * - DB columns: openDb/protectDb honour the opt-in flag and the column length; the sweep seals and unseals
 *   a throwaway table, is a no-op as dry-run (and does not create the key);
 * - repositories that hold credentials open on read and protect on write; the files stay out of packages.
 * Config is a temp dir (restored in finally); the only DB object is a temporary base_zz_* table.
 *
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_once dirname(__DIR__) . '/modules/security/lib/DataClass.php';
require_once dirname(__DIR__) . '/modules/security/lib/DataMap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    if ($ok) {
        echo "OK  {$msg}\n";

        return;
    }
    echo "FAIL {$msg}\n";
    $failed++;
};

if (!Secrets::available()) {
    echo "SKIP libsodium is not available\n";
    exit(0);
}

$root = dirname(__DIR__);
$realCfg = Config::path();
$tmp = sys_get_temp_dir() . '/fs-sec-secrets-' . bin2hex(random_bytes(4));
mkdir($tmp . '/modules', 0755, true);
$ini = $tmp . '/config.ini';
$write = static function (string $body) use ($ini): void {
    file_put_contents($ini, $body);
    @unlink(dirname($ini) . '/modules/bots.ini');
    Config::load($ini);
};
$table = 'base_zz_secret_test';

try {
    putenv('FREESAAS_SECRET_KEY');
    putenv('FREESAAS_SECRET_KEY_FILE');
    $write("[app]\nname=t\n[connect]\npassword=dbpass\n[salts]\nsite=somesaltvalue1234\n[bots]\nstaff_telegram_token=plain-token\nname=x\n");

    // --- envelope -------------------------------------------------------------------------------
    $assert(!is_file($tmp . '/secret.key'), 'no key file before the first seal');
    $assert(Secrets::open('plain', 'ini:a.b') === 'plain', 'plaintext passes through open()');
    $assert(Secrets::seal('', 'x') === '', 'empty value stays empty');
    $sealed = Secrets::seal('s3cret-value', 'db:base_x.col');
    $assert(Secrets::isSealed($sealed) && !str_contains($sealed, 's3cret-value'), 'sealed value is an envelope without the plaintext');
    $assert(is_file($tmp . '/secret.key') && (fileperms($tmp . '/secret.key') & 0777) === 0600, 'key file is created with mode 0600');
    $assert(Secrets::seal($sealed, 'db:base_x.col') === $sealed, 'sealing is idempotent');
    $assert(Secrets::open($sealed, 'db:base_x.col') === 's3cret-value', 'round trip');
    $assert(Secrets::open($sealed, 'db:base_x.other') === '' && isset(Secrets::failures()['db:base_x.other']), 'a value moved to another field does not open and is reported');
    $assert(Secrets::open(substr($sealed, 0, -3) . 'AAA', 'db:base_x.col') === '', 'tampered value does not open');
    $assert(Secrets::seal('s3cret-value', 'db:base_x.col') !== $sealed, 'fresh nonce on every seal');
    $keyBefore = (string)file_get_contents($tmp . '/secret.key');
    Secrets::useDir($tmp);
    Secrets::seal('again', 'db:base_x.col');
    $assert((string)file_get_contents($tmp . '/secret.key') === $keyBefore, 'existing key is never overwritten');
    $st = Secrets::keyStatus();
    $assert($st['present'] && $st['source'] === 'file' && $st['mode'] === '0600' && strlen($st['id']) === 8, 'keyStatus reports file/0600/id without key material');

    // different key -> detected, value never leaks as a blob
    $other = $tmp . '/other';
    mkdir($other);
    Secrets::useDir($other);
    Secrets::seal('x', 'c'); // creates a second key
    $assert(Secrets::open($sealed, 'db:base_x.col') === '' && Secrets::failures()['db:base_x.col'] === 'key_mismatch', 'sealed with another key: key_mismatch, empty value');
    Secrets::useDir($tmp);
    $assert(Secrets::open($sealed, 'db:base_x.col') === 's3cret-value', 'the right key opens it again');

    // missing key
    $none = $tmp . '/none';
    mkdir($none);
    Secrets::useDir($none);
    $assert(Secrets::open($sealed, 'db:base_x.col') === '' && Secrets::failures()['db:base_x.col'] === 'no_key', 'no key: empty value, reason no_key (open() never creates a key)');
    $assert(!is_file($none . '/secret.key'), 'open() does not create a key');
    Secrets::useDir($tmp);

    // env key
    $envKey = base64_encode(random_bytes(32));
    putenv('FREESAAS_SECRET_KEY=' . $envKey);
    Secrets::useDir($tmp);
    $viaEnv = Secrets::seal('env-secret', 'ini:a.b');
    $assert(Secrets::keyStatus()['source'] === 'env' && Secrets::open($viaEnv, 'ini:a.b') === 'env-secret', 'FREESAAS_SECRET_KEY takes precedence over the file');
    putenv('FREESAAS_SECRET_KEY');
    Secrets::useDir($tmp);

    // --- key classification -----------------------------------------------------------------------
    foreach (['access_token', 'worker_token', 'yookassa_secret_key', 'tbank_password', 'alfa_ul_api_key', '1c_apikey', 'webhook_secret', 'channel.1.telegram_token', 'secret_key'] as $key) {
        $assert(Secrets::looksSecretIniKey('x', $key), "credential key: {$key}");
    }
    foreach (['max_tokens', 'token_ttl_hours', 'alfa_ul_token_url', 'seo_keywords', 'worker_token_header_only', 'name', 'base_url'] as $key) {
        $assert(!Secrets::looksSecretIniKey('x', $key), "not a credential: {$key}");
    }
    $assert(!Secrets::looksSecretIniKey('connect', 'password') && !Secrets::looksSecretIniKey('salts', 'site_secret') && !Secrets::looksSecretIniKey('modules', 'x_token'), 'connect/salts/modules are never sealed');

    // --- protect(): opt-in --------------------------------------------------------------------------
    $write("[app]\nname=t\n[bots]\nstaff_telegram_token=plain-token\n");
    $assert(Secrets::protect('abc', 'ini:a.b') === 'abc' && !Secrets::enabled(), 'default: protect() leaves the value plain');
    $write("[app]\nname=t\nsecrets_encrypt=1\n[bots]\nstaff_telegram_token=plain-token\nname=x\n");
    $assert(Secrets::enabled() && Secrets::isSealed(Secrets::protect('abc', 'ini:a.b')), 'secrets_encrypt=1: protect() seals');
    $assert(Secrets::protectDb('', 'base_t', 'C') === '' && Secrets::protectDb(null, 'base_t', 'C') === null, 'protectDb keeps empty/null');
    $long = str_repeat('x', 200);
    $assert(Secrets::protectDb($long, 'base_t', 'C', 64) === $long, 'protectDb keeps the value plain when the envelope would not fit the column');
    $sdb = Secrets::protectDb('tok', 'base_t', 'C');
    $assert(Secrets::isSealed((string)$sdb) && Secrets::openDb($sdb, 'base_t', 'C') === 'tok' && Secrets::openDb('legacy-plain', 'base_t', 'C') === 'legacy-plain', 'openDb opens envelopes and passes legacy plaintext');
    $assert(Secrets::openDb(null, 'base_t', 'C') === null, 'openDb keeps null');

    // --- ini ------------------------------------------------------------------------------------------
    $write("[app]\nname=t\n[connect]\npassword=dbpass\n[bots]\nstaff_telegram_token=plain-token\nstaff_max_token=\nlabel=x\n");
    $assert(Config::get('bots', 'staff_telegram_token') === 'plain-token' && !Config::isSealed('bots', 'staff_telegram_token'), 'legacy plaintext ini keeps working');
    $assert(Config::sealKey('bots', 'staff_telegram_token', true) === true, 'sealKey seals an existing plaintext key');
    $raw = (string)@file_get_contents($tmp . '/modules/bots.ini') . (string)file_get_contents($ini);
    $assert(str_contains($raw, 'enc:v1:') && !str_contains($raw, 'plain-token'), 'the file holds the envelope, not the token');
    $assert(Config::get('bots', 'staff_telegram_token') === 'plain-token', 'in-process value is still readable');
    Config::load($ini);
    $assert(Config::get('bots', 'staff_telegram_token') === 'plain-token' && Config::isSealed('bots', 'staff_telegram_token'), 'reload opens the sealed value transparently');
    Config::set('bots', 'staff_telegram_token', 'rotated-token');
    $raw = (string)@file_get_contents($tmp . '/modules/bots.ini') . (string)file_get_contents($ini);
    $assert(!str_contains($raw, 'rotated-token') && Config::get('bots', 'staff_telegram_token') === 'rotated-token', 'Config::set keeps an already sealed key sealed');
    $assert(Config::sealKey('bots', 'staff_telegram_token', true) === false, 'sealKey is a no-op when already sealed');
    $keys = array_column(array_filter(Config::secretKeys(), static fn (array $k): bool => $k['section'] === 'bots'), 'sealed', 'key');
    $assert(($keys['staff_telegram_token'] ?? null) === true && !isset($keys['staff_max_token']) && !isset($keys['label']), 'secretKeys lists non-empty credential keys with their state');
    $assert(Config::sealKey('bots', 'staff_telegram_token', false) === true, 'sealKey(false) converts back to plaintext');
    $raw = (string)@file_get_contents($tmp . '/modules/bots.ini') . (string)file_get_contents($ini);
    $assert(str_contains($raw, 'rotated-token') && !str_contains($raw, 'enc:v1:'), 'unsealed: plaintext in the file again');

    // new credential with secrets_encrypt=1 is sealed on write; connect/salts are not
    $write("[app]\nname=t\nsecrets_encrypt=1\n[connect]\npassword=dbpass\n");
    Config::set('bots', 'client_max_token', 'new-token');
    Config::set('connect', 'password', 'dbpass2');
    $raw = (string)@file_get_contents($tmp . '/modules/bots.ini') . (string)file_get_contents($ini);
    $assert(!str_contains($raw, 'new-token') && str_contains($raw, 'dbpass2'), 'secrets_encrypt=1: new credentials are sealed, [connect] stays plain');
    Config::load($ini);
    $assert(Config::get('bots', 'client_max_token') === 'new-token' && Config::get('connect', 'password') === 'dbpass2', 'both read back correctly after reload');

    // a sealed ini value whose key is missing must never surface as the blob
    $sealedIni = Secrets::seal('hidden', 'ini:bots.staff_max_token');
    $write("[app]\nname=t\n[bots]\nstaff_max_token={$sealedIni}\n");
    $assert(Config::get('bots', 'staff_max_token') === 'hidden', 'sealed ini value opens with the key');
    Secrets::useDir($none);
    Config::load($ini); // useDir() is re-pointed to dirname($ini) by load(); simulate a lost key by removing the file
    $keyFile = $tmp . '/secret.key';
    $keep = (string)file_get_contents($keyFile);
    unlink($keyFile);
    Config::load($ini);
    $assert(Config::get('bots', 'staff_max_token') === '' && (Secrets::failures()['ini:bots.staff_max_token'] ?? '') === 'no_key', 'lost key: value reads empty and is reported (never the blob)');
    $hs = Health::secretsStatus();
    $assert($hs['status'] === 'fail' && str_contains($hs['message'], 'cannot be opened'), 'Health platform.secrets fails when sealed values cannot be opened');
    file_put_contents($keyFile, $keep);
    chmod($keyFile, 0600);
    Config::load($ini);
    $assert(Config::get('bots', 'staff_max_token') === 'hidden', 'key restored: the value is readable again');
    chmod($keyFile, 0644);
    Secrets::useDir($tmp);
    $assert(Health::secretsStatus()['status'] === 'degraded', 'Health degrades when secret.key is world-readable');
    chmod($keyFile, 0600);

    // --- DB sweep on a throwaway table ----------------------------------------------------------------
    $pdo = Database::pdo();
    $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
    $pdo->exec("CREATE TABLE `{$table}` (ID INT UNSIGNED NOT NULL AUTO_INCREMENT, TOKEN VARCHAR(120) NULL, PRIMARY KEY (ID)) ENGINE=InnoDB");
    $ins = $pdo->prepare("INSERT INTO `{$table}` (TOKEN) VALUES (?)");
    foreach (['t-one', 't-two', '', null, str_repeat('z', 110)] as $v) {
        $ins->execute([$v]);
    }
    $write("[app]\nname=t\n");
    @unlink($keyFile);
    $dry = SecretsSweep::column($table, 'TOKEN', true, false);
    $assert($dry['rows'] === 3 && $dry['plain'] === 3 && $dry['changed'] === 2 && $dry['too_long'] === 1, 'dry run: counts only, the long value is flagged as too long for the column');
    $assert(!is_file($keyFile), 'dry run does not create the key');
    $assert(SecretsSweep::column($table, 'TOKEN', true, true)['changed'] === 2, 'apply: seals the short rows');
    $rows = $pdo->query("SELECT TOKEN FROM `{$table}` WHERE TOKEN LIKE 'enc:v1:%'")->fetchAll(PDO::FETCH_COLUMN);
    $assert(count($rows) === 2 && is_file($keyFile), 'stored rows are envelopes and the key was created on apply');
    $again = SecretsSweep::column($table, 'TOKEN', true, true);
    $assert($again['changed'] === 0 && $again['sealed'] === 2, 'second run is a no-op');
    $un = SecretsSweep::column($table, 'TOKEN', false, true);
    $assert($un['changed'] === 2, 'unseal restores plaintext');
    $vals = $pdo->query("SELECT TOKEN FROM `{$table}` WHERE TOKEN IN ('t-one','t-two')")->fetchAll(PDO::FETCH_COLUMN);
    $assert(count($vals) === 2, 'plaintext values are back');
    SecretsSweep::column($table, 'TOKEN', true, true);
    unlink($keyFile);
    Secrets::useDir($tmp);
    $lost = SecretsSweep::column($table, 'TOKEN', false, true);
    $assert($lost['unreadable'] === 2 && $lost['changed'] === 0, 'unreadable sealed rows are reported and never overwritten');
    $assert(count($pdo->query("SELECT 1 FROM `{$table}` WHERE TOKEN LIKE 'enc:v1:%'")->fetchAll()) === 2, 'rows are untouched without the key');

    // --- code guards ------------------------------------------------------------------------------------
    $src = static fn (string $rel): string => (string)file_get_contents($root . '/' . $rel);
    foreach ([
        'modules/banks/lib/BankConnectionsRepository.php' => ['openRow', 'protectDb'],
        'modules/banks/lib/BanksIntegrationRepository.php' => ['openRow', 'protectDb'],
        'modules/gcal/lib/GcalSyncRepository.php' => ['openRow', 'protectDb'],
        'modules/mail/lib/MailAccountsRepository.php' => ['openRow', 'protectDb'],
        'modules/liquid_assets/lib/TinvestAccountsRepository.php' => ['openDb', 'protectDb'],
    ] as $file => $needles) {
        $code = $src($file);
        $assert(str_contains($code, $needles[0]) && str_contains($code, $needles[1]), "{$file} opens on read and protects on write");
    }
    // every declared sealed column is classified "secret" and every declaring module validates
    foreach (glob($root . '/modules/*/module.json') ?: [] as $file) {
        $meta = json_decode((string)file_get_contents($file), true);
        if (!is_array($meta) || empty($meta['data']['sealed'])) {
            continue;
        }
        $errs = array_filter(DataMap::validateManifest($meta), static fn (string $e): bool => str_contains($e, 'sealed'));
        $assert($errs === [], 'data.sealed valid in ' . basename(dirname($file)) . ($errs ? ': ' . implode('; ', $errs) : ''));
    }
    foreach (['.gitignore', '.dockerignore', 'bin/ftp-mirror.sh', 'bin/build-release-artifacts.sh', 'app/Update/UpdateOverlay.php'] as $file) {
        $assert(str_contains($src($file), 'cfg/secret.key'), "{$file} keeps cfg/secret.key out of packages/overlays");
    }
} finally {
    try {
        Database::pdo()->exec("DROP TABLE IF EXISTS `{$table}`");
    } catch (Throwable $e) {
        // ignore
    }
    putenv('FREESAAS_SECRET_KEY');
    Config::load($realCfg);
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($tmp);
}

echo $failed === 0 ? "\nAll secrets checks passed.\n" : "\n{$failed} check(s) failed.\n";
exit($failed === 0 ? 0 : 1);
