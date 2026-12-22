#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Security regressions for config secrets at rest (isolated temp config, no real cfg touched):
 * - app.secret_file_mode makes NEW ini files owner-only; unset keeps legacy behaviour;
 * - existing files keep their mode (no surprise chmod);
 * - modes granting "other" bits are ignored;
 * - Health platform.secret_files reports world-readable config files.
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

$realPath = Config::path();
$tmp = sys_get_temp_dir() . '/fs-sec-config-' . bin2hex(random_bytes(4));
mkdir($tmp . '/modules', 0755, true);
$mode = static fn(string $f): int => (int)(fileperms($f) & 0777);
$cleanup = static function () use ($tmp): void {
    foreach (glob($tmp . '/modules/*') ?: [] as $f) {
        @unlink($f);
    }
    foreach (glob($tmp . '/*') ?: [] as $f) {
        is_dir($f) ? @rmdir($f) : @unlink($f);
    }
    @rmdir($tmp);
};

try {
    // 1) Legacy: key unset -> process umask decides, mode not forced.
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n");
    chmod($tmp . '/config.ini', 0644);
    Config::load($tmp . '/config.ini');
    $assert(Config::secretFileMode() === null, 'secret_file_mode unset -> legacy (null)');

    // 2) Strict: new module ini is owner-only.
    file_put_contents($tmp . '/config.ini', "[app]\nsecret_file_mode=0600\n");
    chmod($tmp . '/config.ini', 0644);
    Config::load($tmp . '/config.ini');
    $assert(Config::secretFileMode() === 0600, 'secret_file_mode=0600 parsed');
    Config::set('sectest', 'token', 'abc');
    $assert(is_file($tmp . '/modules/sectest.ini') && $mode($tmp . '/modules/sectest.ini') === 0600, 'new module ini created 0600');

    // 3) Existing file keeps whatever mode it had.
    chmod($tmp . '/modules/sectest.ini', 0640);
    Config::set('sectest', 'token', 'def');
    $assert($mode($tmp . '/modules/sectest.ini') === 0640, 'existing file mode preserved on rewrite');

    // 4) Unsafe / garbage values are ignored.
    foreach (['0644', '0777', 'rw', '9999', ''] as $bad) {
        file_put_contents($tmp . '/config.ini', "[app]\nsecret_file_mode={$bad}\n");
        Config::load($tmp . '/config.ini');
        $assert(Config::secretFileMode() === null, "ignored secret_file_mode='{$bad}'");
    }

    // 5) Health flags a world-readable config file.
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n");
    chmod($tmp . '/config.ini', 0644);
    Config::load($tmp . '/config.ini');
    $assert(Health::secretFilesStatus()['status'] === 'degraded', 'Health: 0644 config -> degraded');
    chmod($tmp . '/config.ini', 0600);
    foreach (glob($tmp . '/modules/*.ini') ?: [] as $f) {
        chmod($f, 0600);
    }
    $assert(Health::secretFilesStatus()['status'] === 'ok', 'Health: 0600 config -> ok');

    // 6) Login lockout message: legacy by default, uniform with app.login_uniform_errors=1.
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n");
    Config::load($tmp . '/config.ini');
    $assert(Auth::loginErrorKey('locked') === 'core.login.error.locked', 'lockout message: legacy default');
    $assert(Auth::loginErrorKey('nonsense') === 'core.login.error.bad_credentials', 'unknown status -> bad credentials');
    file_put_contents($tmp . '/config.ini', "[app]\nlogin_uniform_errors=1\n");
    Config::load($tmp . '/config.ini');
    $assert(Auth::loginErrorKey('locked') === 'core.login.error.bad_credentials', 'lockout message: uniform when enabled');
    $assert(Auth::loginErrorKey('disabled') === 'core.login.error.disabled', 'disabled still explained (password was correct)');

    // 8) Worker/job tokens: query/form fallback by default, header-only when app.worker_token_header_only=1.
    $getBak = $_GET;
    $postBak = $_POST;
    $_GET = ['token' => 'q-secret'];
    $_POST = [];
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n");
    Config::load($tmp . '/config.ini');
    $assert(AgentAuth::queryToken() === 'q-secret', 'worker token: query fallback works by default (legacy)');
    file_put_contents($tmp . '/config.ini', "[app]\nworker_token_header_only=1\n");
    Config::load($tmp . '/config.ini');
    $assert(AgentAuth::queryToken() === '', 'worker token: query ignored when header-only');
    $_POST = ['token' => 'p-secret'];
    $assert(AgentAuth::queryToken() === '', 'worker token: form body ignored when header-only');
    $_GET = $getBak;
    $_POST = $postBak;

    // Static lock: job/worker auth classes must not read $_GET['token'] directly (webhook tokens excepted).
    $direct = [];
    foreach (glob(dirname(__DIR__) . '/modules/*/lib/*Auth.php') ?: [] as $f) {
        foreach (file($f) ?: [] as $i => $line) {
            if (strpos($line, "\$_GET['token']") !== false && stripos($line, 'WEBHOOK') === false) {
                $direct[] = basename($f) . ':' . ($i + 1);
            }
        }
    }
    $assert($direct === [], 'no direct $_GET[token] in worker/job auth classes ' . implode(',', $direct));

    // 9) Integration SSRF guard: legacy off by default, strict with app.outbound_guard_integrations=1.
    file_put_contents($tmp . '/config.ini', "[app]\nname=t\n");
    Config::load($tmp . '/config.ini');
    $g = SafeHttp::guardIntegration('http://169.254.169.254/latest');
    $assert($g['ok'] && $g['opts'] === [], 'integration guard: off by default (legacy, URL untouched)');
    file_put_contents($tmp . '/config.ini', "[app]\noutbound_guard_integrations=1\n");
    Config::load($tmp . '/config.ini');
    foreach (['http://169.254.169.254/latest', 'https://169.254.169.254/', 'https://127.0.0.1/x', 'https://localhost/x', 'http://93.184.216.34/', 'https://user:p@93.184.216.34/'] as $bad) {
        $assert(!SafeHttp::guardIntegration($bad)['ok'], "integration guard blocks {$bad}");
    }
    $ok = SafeHttp::guardIntegration('https://93.184.216.34/api');
    $assert($ok['ok'] && isset($ok['opts'][CURLOPT_RESOLVE]) && $ok['opts'][CURLOPT_FOLLOWLOCATION] === false, 'integration guard: public https passes, DNS pinned, redirects off');
    $assert(!SafeHttp::guardIntegration('https://192.168.1.10/')['ok'], 'integration guard: LAN blocked by default');
    file_put_contents($tmp . '/config.ini', "[app]\noutbound_guard_integrations=1\noutbound_allow_private=1\n");
    Config::load($tmp . '/config.ini');
    $assert(SafeHttp::guardIntegration('https://192.168.1.10/')['ok'], 'integration guard: LAN allowed with outbound_allow_private=1');
    $assert(!SafeHttp::guardIntegration('https://169.254.169.254/')['ok'], 'integration guard: metadata host still blocked with LAN opt-in');
    foreach (['bitrix/lib/BitrixApiClient', 'amocrm/lib/AmocrmApiClient', 'clientics/lib/ClienticsApiClient'] as $c) {
        $assert(
            str_contains((string)file_get_contents(dirname(__DIR__) . '/modules/' . $c . '.php'), 'SafeHttp::guardIntegration('),
            "{$c} goes through the guard"
        );
    }

    // 7) runAs rejects an expired account (same eligibility as login / session guard).
    $src = (string)file_get_contents(dirname(__DIR__) . '/app/Auth.php');
    $assert(
        preg_match('/function runAs\(.*?\$expire\s*=\s*\(int\)\(\$row\[\'expire\'\]/s', $src) === 1,
        'Auth::runAs checks account expiry'
    );
} finally {
    if ($realPath !== '') {
        Config::load($realPath);
    }
    $cleanup();
}

exit($failed > 0 ? 1 : 0);
