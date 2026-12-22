#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * TLS verification must stay on. A literal CURLOPT_SSL_VERIFYPEER => false (or false as the
 * 3rd arg of curl_setopt) is allowed only in allow-listed files that pair it with an explicit
 * opt-in or a pinned key. Also locks bin/ftp-mirror.sh to verify TLS unless opted out.
 *
 * Exit: 0 ok, 1 fail
 */
$root = dirname(__DIR__);
$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK   ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};

/** file => marker that must appear in the same file (opt-in flag / key pin). */
$allowed = [
    'modules/bots/lib/BotClient.php' => 'maxSslInsecure',
    'app/EdgeHostClient.php' => 'CURLOPT_PINNEDPUBLICKEY',
    'modules/assistant_groups/lib/MaxGroupSpike.php' => 'maxSslInsecure',
    'modules/terminals/lib/OnecClient.php' => '$verifySsl',
];

$files = [];
foreach (['app', 'modules'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = $f->getPathname();
        if (substr($p, -4) === '.php' && strpos($p, '/vendor/') === false) {
            $files[] = $p;
        }
    }
}

$bad = 0;
foreach ($files as $path) {
    $rel = substr($path, strlen($root) + 1);
    $src = (string)file_get_contents($path);
    if (stripos($src, 'VERIFYPEER') === false) {
        continue;
    }
    $literalFalse = preg_match('/VERIFYPEER\s*(=>|,)\s*false\b/i', $src) === 1;
    if (!$literalFalse) {
        continue;
    }
    $marker = $allowed[$rel] ?? null;
    if ($marker === null || strpos($src, $marker) === false) {
        $assert(false, "{$rel}: literal VERIFYPEER=false without allow-list/opt-in marker");
        $bad++;
    }
}
$assert($bad === 0, 'no unguarded VERIFYPEER=false in app/ and modules/');

$ftp = (string)@file_get_contents($root . '/bin/ftp-mirror.sh');
$assert(strpos($ftp, 'FREESAAS_FTP_INSECURE') !== false, 'ftp-mirror.sh: TLS opt-out is explicit (FREESAAS_FTP_INSECURE)');
$assert(strpos($ftp, 'ssl:verify-certificate yes') !== false, 'ftp-mirror.sh: verifies certificate by default');
$assert(strpos($ftp, 'ftp:ssl-force yes') !== false, 'ftp-mirror.sh: forces TLS by default');
$assert(
    preg_match('/^set ssl:verify-certificate no/m', $ftp) !== 1,
    'ftp-mirror.sh: no unconditional verify-certificate no'
);

exit($failed > 0 ? 1 : 0);
