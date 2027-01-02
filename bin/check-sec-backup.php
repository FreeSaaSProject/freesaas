#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Backup restore integrity (read side only; pack writing is not touched):
 * - a pack whose files match manifest.json sha256/size unpacks normally;
 * - a tampered / corrupted file is refused BEFORE any restore step (enforce), logged in warn, ignored in off;
 * - legacy manifests (no hashes) and files listed but absent never reject a pack;
 * - extractTar does not write outside the target dir and does not create links.
 * Uses temp dirs and an isolated temp config only.
 *
 * Exit: 0 ok, 1 fail
 */
if (!is_dir(dirname(__DIR__) . '/modules/backups')) {
    echo "SKIP modules/backups is not on disk\n";
    exit(0);
}

require_once dirname(__DIR__) . '/app/bootstrap.php';
$loader = dirname(__DIR__) . '/modules/backups/lib/BackupLibs.php';
if (!is_file($loader)) {
    echo "SKIP modules/backups libraries missing on disk\n";
    exit(0);
}
require_once $loader;
BackupLibs::boot();

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK   ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

/** Minimal ustar entry. */
$tarEntry = static function (string $name, string $data, string $type = '0', string $link = ''): string {
    $h = str_pad($name, 100, "\0")
        . sprintf('%07o', 0644) . "\0"
        . sprintf('%07o', 0) . "\0" . sprintf('%07o', 0) . "\0"
        . sprintf('%011o', strlen($data)) . "\0"
        . sprintf('%011o', 0) . "\0"
        . '        '
        . $type
        . str_pad($link, 100, "\0")
        . "ustar\0" . '00'
        . str_pad('', 32, "\0") . str_pad('', 32, "\0")
        . str_pad('', 8, "\0") . str_pad('', 8, "\0")
        . str_pad('', 155, "\0");
    $h = str_pad($h, 512, "\0");
    $sum = 0;
    for ($i = 0; $i < 512; $i++) {
        $sum += ord($h[$i]);
    }
    $h = substr($h, 0, 148) . sprintf('%06o', $sum) . "\0 " . substr($h, 156);
    $pad = (512 - (strlen($data) % 512)) % 512;

    return $h . $data . str_repeat("\0", $pad);
};
$tarEnd = str_repeat("\0", 1024);

$tmp = sys_get_temp_dir() . '/fs-sec-backup-' . bin2hex(random_bytes(4));
mkdir($tmp, 0755, true);
$realCfg = Config::path();
$rm = static function (string $p) use (&$rm): void {
    if (is_link($p) || is_file($p)) {
        @unlink($p);
        return;
    }
    foreach (glob($p . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (in_array(basename($f), ['.', '..'], true)) {
            continue;
        }
        $rm($f);
    }
    @rmdir($p);
};

$setMode = static function (string $mode) use ($tmp): void {
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n[backups]\nverify_on_restore={$mode}\n");
    Config::load($tmp . '/config.ini');
};

try {
    $db = gzencode("-- dump\nINSERT INTO t VALUES (1);\n");
    $sha = hash('sha256', $db);
    $manifest = static fn(array $files): string => (string)json_encode(['format' => 3, 'kind' => 'light', 'files' => $files]);
    $goodFiles = [['name' => 'db.sql.gz', 'bytes' => strlen($db), 'sha256' => $sha]];

    $build = static function (string $file, string $dbData, string $manifestJson) use ($tarEntry, $tarEnd): void {
        file_put_contents(
            $file,
            $tarEntry('db.sql.gz', $dbData) . $tarEntry('manifest.json', $manifestJson) . $tarEnd
        );
    };
    $try = static function (string $pack) use ($tmp): ?string {
        try {
            $r = BackupRestore::prepareLocal($pack, '');
            return $r['ok'] ? null : 'not ok';
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    };

    $setMode('enforce');
    $build($tmp . '/good.tar', $db, $manifest($goodFiles));
    $assert($try($tmp . '/good.tar') === null, 'intact pack unpacks (enforce)');

    $tampered = $db;
    $tampered[10] = $tampered[10] === 'A' ? 'B' : 'A'; // same size, different bytes
    $build($tmp . '/tamper.tar', $tampered, $manifest($goodFiles));
    $err = $try($tmp . '/tamper.tar');
    $assert($err !== null && str_contains($err, 'sha256 mismatch'), 'same-size tampering is refused before restore');

    $build($tmp . '/short.tar', substr($db, 0, -4), $manifest($goodFiles));
    $err = $try($tmp . '/short.tar');
    $assert($err !== null && str_contains($err, 'size'), 'truncated artifact is refused');

    $build($tmp . '/legacy.tar', $db, $manifest([['name' => 'db.sql.gz']]));
    $assert($try($tmp . '/legacy.tar') === null, 'legacy manifest without hashes is never rejected');

    file_put_contents($tmp . '/nomanifest.tar', $tarEntry('db.sql.gz', $db) . $tarEnd);
    $assert($try($tmp . '/nomanifest.tar') === null, 'pack without manifest.json is not rejected');

    $build($tmp . '/ghost.tar', $db, $manifest(array_merge($goodFiles, [['name' => 'files-x.tar', 'bytes' => 99, 'sha256' => str_repeat('a', 64)]])));
    $assert($try($tmp . '/ghost.tar') === null, 'artifact listed but absent in pack does not reject it');

    $setMode('warn');
    $assert($try($tmp . '/tamper.tar') === null, 'warn mode: mismatch is logged, restore allowed');
    $setMode('off');
    $assert($try($tmp . '/tamper.tar') === null, 'off mode: check skipped');
    $setMode('bogus');
    $assert(BackupConfig::verifyMode() === 'enforce', 'unknown mode falls back to enforce');

    // Round trip through the REAL writer (BackupTarWriter) with runner-style hashing: must never be rejected.
    $setMode('enforce');
    mkdir($tmp . '/work', 0755, true);
    file_put_contents($tmp . '/work/db.sql.gz', $db);
    $big = random_bytes(700_000); // spans several 512-byte blocks and a non-aligned tail
    file_put_contents($tmp . '/work/cfg.tar', $big . 'tail');
    $arts = [];
    foreach (['db.sql.gz', 'cfg.tar'] as $n) {
        $arts[] = ['path' => $tmp . '/work/' . $n, 'name' => $n, 'sha256' => hash_file('sha256', $tmp . '/work/' . $n), 'bytes' => (int)filesize($tmp . '/work/' . $n)];
    }
    $man = ['format' => 3, 'kind' => 'light', 'files' => array_map(static fn(array $a): array => [
        'name' => $a['name'], 'bytes' => $a['bytes'], 'sha256' => $a['sha256'], 'encrypted' => false,
    ], $arts)];
    file_put_contents($tmp . '/work/manifest.json', json_encode($man));
    $list = [];
    foreach (array_merge($arts, [['path' => $tmp . '/work/manifest.json', 'name' => 'manifest.json']]) as $a) {
        $list[] = ['path' => $a['path'], 'name' => $a['name'], 'size' => (int)filesize($a['path']), 'mtime' => (int)filemtime($a['path'])];
    }
    $state = [];
    for ($i = 0; $i < 50; $i++) {
        $r = BackupTarWriter::tick($tmp . '/real.tar', $list, $state, 10);
        $state = $r['state'];
        if (!empty($r['done'])) {
            break;
        }
    }
    $assert(is_file($tmp . '/real.tar'), 'real writer produced a pack');
    $assert($try($tmp . '/real.tar') === null, 'pack from the real tar writer passes verification (no false reject)');

    // extractTar containment: traversal, absolute name, symlink entry.
    $evil = $tarEntry('ok.txt', 'fine')
        . $tarEntry('../escape.txt', 'x')
        . $tarEntry('sub/../../escape2.txt', 'x')
        . $tarEntry('/abs-name.txt', 'inside')
        . $tarEntry('link', '', '2', '/etc/passwd')
        . $tarEnd;
    file_put_contents($tmp . '/evil.tar', $evil);
    mkdir($tmp . '/out', 0755, true);
    BackupRestore::extractTar($tmp . '/evil.tar', $tmp . '/out');
    $assert(is_file($tmp . '/out/ok.txt'), 'extract: regular file written');
    $assert(!file_exists($tmp . '/escape.txt') && !file_exists($tmp . '/escape2.txt'), 'extract: ../ entries are not written outside');
    $assert(!file_exists('/abs-name.txt'), 'extract: absolute name does not reach the filesystem root');
    $assert(!is_link($tmp . '/out/link') && !file_exists($tmp . '/out/link'), 'extract: symlink entries are not created');
} finally {
    if ($realCfg !== '') {
        Config::load($realCfg);
    }
    $rm($tmp);
}

exit($failed > 0 ? 1 : 0);
