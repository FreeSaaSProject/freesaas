#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Release signing for the update engine (author side). Not shipped logic: instances only verify
 * (`UpdateTrust`), they never need this script or any private key.
 *
 *   php bin/sign-release.php keygen [--dir=~/.freesaas-signing] [--install]
 *       makes TWO ed25519 keys (primary + backup), each private key encrypted with its own passphrase.
 *       --install copies both PUBLIC keys to app/Update/trust/{primary,backup}.pub.
 *       Passphrases: prompt, or env FREESAAS_SIGN_PASSPHRASE_PRIMARY / FREESAAS_SIGN_PASSPHRASE_BACKUP.
 *   php bin/sign-release.php fingerprint --key=<file>|--pub=<base64>
 *   php bin/sign-release.php sign --key=<file> [--dir=<folder>] [--introduce=<b64,..>] [--revoke=<id,..>] [--allow-dirty]
 *       writes release-manifest.json + release-manifest.sig into the folder (default: repo root, files =
 *       `git ls-files`; with --dir: every regular file of the folder). Passphrase: prompt or
 *       env FREESAAS_SIGN_PASSPHRASE.
 *   php bin/sign-release.php verify [--dir=<folder>] (--pub=<base64>|--key=<file>)
 *
 * Rotation / recovery: sign a release with the BACKUP key and --introduce=<new public key> and
 * --revoke=<lost key id>; instances that trust the backup key accept it and switch over.
 * See docs/agents/update.md.
 */
require_once dirname(__DIR__) . '/app/Update/UpdateTrust.php';
// UpdateTrust references UpdateConfig/UpdateFs only inside methods we do not call here.

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "PHP sodium extension is required\n");
    exit(2);
}

$argvList = array_slice($argv, 1);
$cmd = array_shift($argvList) ?? '';
$opts = [];
foreach ($argvList as $a) {
    if (strncmp($a, '--', 2) === 0) {
        $kv = explode('=', substr($a, 2), 2);
        $opts[$kv[0]] = $kv[1] ?? '1';
    }
}

function sr_fail(string $msg, int $code = 1): never
{
    fwrite(STDERR, $msg . "\n");
    exit($code);
}

function sr_passphrase(string $envName, string $prompt, bool $confirm): string
{
    $env = getenv($envName);
    if (is_string($env) && $env !== '') {
        return $env;
    }
    $read = static function (string $p): string {
        fwrite(STDERR, $p);
        $tty = function_exists('posix_isatty') && posix_isatty(STDIN);
        if ($tty) {
            @shell_exec('stty -echo');
        }
        $line = (string)fgets(STDIN);
        if ($tty) {
            @shell_exec('stty echo');
            fwrite(STDERR, "\n");
        }
        return rtrim($line, "\r\n");
    };
    $pass = $read($prompt . ': ');
    if ($pass === '') {
        sr_fail('Empty passphrase refused');
    }
    if ($confirm && $read($prompt . ' (again): ') !== $pass) {
        sr_fail('Passphrases differ');
    }
    return $pass;
}

/** @return array{v:int,alg:string,pub:string,salt:string,nonce:string,box:string,ops:int,mem:int} */
function sr_seal_private(string $secret, string $pub, string $pass): array
{
    $ops = SODIUM_CRYPTO_PWHASH_OPSLIMIT_MODERATE;
    $mem = SODIUM_CRYPTO_PWHASH_MEMLIMIT_MODERATE;
    $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
    $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pass, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $box = sodium_crypto_secretbox($secret, $nonce, $key);
    sodium_memzero($key);
    return [
        'v' => 1,
        'alg' => 'ed25519',
        'pub' => base64_encode($pub),
        'salt' => base64_encode($salt),
        'nonce' => base64_encode($nonce),
        'box' => base64_encode($box),
        'ops' => $ops,
        'mem' => $mem,
    ];
}

/** @return array{secret:string,pub:string} */
function sr_open_private(string $file, string $pass): array
{
    $doc = json_decode((string)@file_get_contents($file), true);
    if (!is_array($doc) || ($doc['alg'] ?? '') !== 'ed25519') {
        sr_fail("Not a signing key file: {$file}");
    }
    $salt = base64_decode((string)$doc['salt'], true);
    $nonce = base64_decode((string)$doc['nonce'], true);
    $box = base64_decode((string)$doc['box'], true);
    if (!is_string($salt) || !is_string($nonce) || !is_string($box)) {
        sr_fail('Malformed key file');
    }
    $key = sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $pass, $salt, (int)$doc['ops'], (int)$doc['mem'], SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    $secret = sodium_crypto_secretbox_open($box, $nonce, $key);
    sodium_memzero($key);
    if ($secret === false) {
        sr_fail('Wrong passphrase or damaged key file');
    }
    return ['secret' => $secret, 'pub' => (string)base64_decode((string)$doc['pub'], true)];
}

/** @return list<string> */
function sr_list(string $v): array
{
    return array_values(array_filter(array_map('trim', explode(',', $v)), static fn (string $s): bool => $s !== ''));
}

/** @return list<string> relative paths */
function sr_files(string $root, bool $git): array
{
    $skip = [UpdateTrust::MANIFEST, UpdateTrust::SIG];
    $out = [];
    if ($git) {
        $raw = (string)shell_exec('git -C ' . escapeshellarg($root) . ' ls-files -z');
        foreach (explode("\0", $raw) as $rel) {
            if ($rel !== '' && !in_array($rel, $skip, true) && is_file($root . '/' . $rel) && !is_link($root . '/' . $rel)) {
                $out[] = $rel;
            }
        }
    } else {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile() || $f->isLink()) {
                continue;
            }
            $rel = str_replace('\\', '/', substr($f->getPathname(), strlen($root) + 1));
            if (in_array($rel, $skip, true) || str_starts_with($rel, '.git/') || basename($rel) === '.DS_Store') {
                continue;
            }
            $out[] = $rel;
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

switch ($cmd) {
    case 'keygen':
        $dir = (string)($opts['dir'] ?? (getenv('HOME') ?: '.') . '/.freesaas-signing');
        if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
            sr_fail("Cannot create {$dir}");
        }
        $trustDir = dirname(__DIR__) . '/app/Update/trust';
        foreach (['primary', 'backup'] as $name) {
            $file = $dir . '/' . $name . '.key';
            if (file_exists($file)) {
                sr_fail("Refusing to overwrite {$file}");
            }
            $pass = sr_passphrase('FREESAAS_SIGN_PASSPHRASE_' . strtoupper($name), "Passphrase for the {$name} key", true);
            $pair = sodium_crypto_sign_keypair();
            $secret = sodium_crypto_sign_secretkey($pair);
            $pub = sodium_crypto_sign_publickey($pair);
            file_put_contents($file, json_encode(sr_seal_private($secret, $pub, $pass), JSON_PRETTY_PRINT) . "\n");
            chmod($file, 0600);
            sodium_memzero($secret);
            echo "{$name}: key id " . UpdateTrust::keyId($pub) . "\n  public: " . base64_encode($pub) . "\n  private (encrypted): {$file}\n";
            if (!empty($opts['install'])) {
                if (!is_dir($trustDir) && !mkdir($trustDir, 0755, true)) {
                    sr_fail("Cannot create {$trustDir}");
                }
                file_put_contents(
                    $trustDir . '/' . $name . '.pub',
                    '# FreeSaaS release signing key (' . $name . '), id ' . UpdateTrust::keyId($pub) . "\n" . base64_encode($pub) . "\n"
                );
                echo "  installed: app/Update/trust/{$name}.pub\n";
            }
        }
        echo "\nStore the backup key and its passphrase offline, apart from the primary.\n"
            . "Publish both key ids through a second channel (site, README) so owners can check them.\n";
        break;

    case 'fingerprint':
        if (!empty($opts['key'])) {
            $doc = json_decode((string)@file_get_contents((string)$opts['key']), true);
            $raw = is_array($doc) ? base64_decode((string)($doc['pub'] ?? ''), true) : false;
        } else {
            $raw = UpdateTrust::decodeKey((string)($opts['pub'] ?? ''));
        }
        if (!is_string($raw) || strlen($raw) !== 32) {
            sr_fail('Give --key=<file> or --pub=<base64>');
        }
        echo UpdateTrust::keyId($raw) . "\n";
        break;

    case 'sign':
        $keyFile = (string)($opts['key'] ?? '');
        if ($keyFile === '' || !is_file($keyFile)) {
            sr_fail('--key=<file> is required');
        }
        $git = empty($opts['dir']);
        $root = $git ? dirname(__DIR__) : rtrim((string)$opts['dir'], '/');
        if (!is_dir($root)) {
            sr_fail("Not a directory: {$root}");
        }
        if ($git && empty($opts['allow-dirty'])) {
            $dirty = trim((string)shell_exec('git -C ' . escapeshellarg($root) . ' status --porcelain --untracked-files=no'));
            if ($dirty !== '') {
                sr_fail("Working tree has uncommitted changes; commit first (or --allow-dirty):\n" . $dirty);
            }
        }
        $introduce = sr_list((string)($opts['introduce'] ?? ''));
        foreach ($introduce as $b64) {
            if (UpdateTrust::decodeKey($b64) === null) {
                sr_fail('--introduce: not a base64 32-byte public key: ' . $b64);
            }
        }
        $revoke = array_map('strtolower', sr_list((string)($opts['revoke'] ?? '')));
        foreach ($revoke as $id) {
            if (!preg_match('/^[0-9a-f]{16}$/', $id)) {
                sr_fail('--revoke: key id must be 16 hex chars: ' . $id);
            }
        }
        $key = sr_open_private($keyFile, sr_passphrase('FREESAAS_SIGN_PASSPHRASE', 'Signing key passphrase', false));
        $myId = UpdateTrust::keyId($key['pub']);
        if (in_array($myId, $revoke, true)) {
            sr_fail('A key cannot revoke itself (instances ignore it); sign with another key.');
        }
        $files = [];
        foreach (sr_files($root, $git) as $rel) {
            $h = hash_file('sha256', $root . '/' . $rel);
            if (!is_string($h)) {
                sr_fail("Cannot read {$rel}");
            }
            $files[$rel] = $h;
        }
        $manifest = ['format' => 1, 'created' => gmdate('c'), 'files' => $files];
        if ($introduce !== []) {
            $manifest['introduce'] = $introduce;
        }
        if ($revoke !== []) {
            $manifest['revoke'] = $revoke;
        }
        $raw = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
        $sig = sodium_crypto_sign_detached($raw, $key['secret']);
        sodium_memzero($key['secret']);
        file_put_contents($root . '/' . UpdateTrust::MANIFEST, $raw);
        file_put_contents($root . '/' . UpdateTrust::SIG, json_encode(['alg' => 'ed25519', 'key_id' => $myId, 'sig' => base64_encode($sig)], JSON_UNESCAPED_SLASHES) . "\n");
        echo 'Signed ' . count($files) . " files with key {$myId}\n";
        if ($git) {
            echo "Commit " . UpdateTrust::MANIFEST . ' and ' . UpdateTrust::SIG . " so branch/tag archives contain them.\n";
        }
        break;

    case 'verify':
        $root = rtrim((string)($opts['dir'] ?? dirname(__DIR__)), '/');
        $pub = null;
        if (!empty($opts['key'])) {
            $doc = json_decode((string)@file_get_contents((string)$opts['key']), true);
            $pub = is_array($doc) ? base64_decode((string)($doc['pub'] ?? ''), true) : false;
        } elseif (!empty($opts['pub'])) {
            $pub = UpdateTrust::decodeKey((string)$opts['pub']);
        }
        if (!is_string($pub) || strlen($pub) !== 32) {
            sr_fail('Give --pub=<base64> or --key=<file>');
        }
        $manifestRaw = (string)@file_get_contents($root . '/' . UpdateTrust::MANIFEST);
        $sigDoc = json_decode((string)@file_get_contents($root . '/' . UpdateTrust::SIG), true);
        $sig = is_array($sigDoc) ? base64_decode((string)($sigDoc['sig'] ?? ''), true) : false;
        if ($manifestRaw === '' || !is_string($sig) || !sodium_crypto_sign_verify_detached($sig, $manifestRaw, $pub)) {
            sr_fail('BAD signature');
        }
        $listed = (json_decode($manifestRaw, true)['files'] ?? []);
        $bad = 0;
        foreach ($listed as $rel => $want) {
            $h = is_file($root . '/' . $rel) ? hash_file('sha256', $root . '/' . $rel) : '';
            if (!is_string($h) || !hash_equals((string)$want, $h)) {
                echo "MISMATCH {$rel}\n";
                $bad++;
            }
        }
        if ($bad > 0) {
            sr_fail("{$bad} file(s) differ from the manifest");
        }
        echo 'OK signature valid, ' . count($listed) . " files match\n";
        break;

    default:
        sr_fail("Usage: sign-release.php keygen|fingerprint|sign|verify (see header of this file)", 2);
}
