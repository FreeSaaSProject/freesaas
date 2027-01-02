#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * CSRF helper regressions (no HTTP server).
 * Exit: 0 ok, 1 fail
 */
require_once dirname(__DIR__) . '/app/bootstrap.php';

$failed = 0;
$assert = static function (bool $ok, string $msg) use (&$failed): void {
    echo ($ok ? 'OK  ' : 'FAIL ') . $msg . "\n";
    if (!$ok) {
        $failed++;
    }
};
$skip = static function (string $msg): void {
    echo "SKIP $msg\n";
};

$assert(Csrf::isExemptPath('/agent'), 'exempt /agent exact');
$assert(Csrf::isExemptPath('/agent/bootstrap'), 'exempt agent');
$assert(!Csrf::isExemptPath('/agents'), 'not exempt /agents');
$assert(!Csrf::isExemptPath('/agent-ops'), 'not exempt /agent-ops');
$assert(!Csrf::isExemptPath('/bots/webhook/telegram/x'), 'product webhook is not a platform CSRF exemption');
$assert(!Csrf::isExemptPath('/oauth/token'), 'oauth token is not a platform CSRF exemption');
$assert(!Csrf::isExemptPath('/oauth/authorize'), 'oauth authorize needs CSRF');
$assert(!Csrf::isExemptPath('/llm/mcp'), 'mcp is not a platform CSRF exemption');
$assert(Csrf::isExemptPath('/cron/tick'), 'exempt cron tick');
$assert(Csrf::isExemptPath('/.well-known/oauth-authorization-server'), 'exempt well-known');
$assert(!Csrf::isExemptPath('/audio/jobs/ingest'), 'audio jobs are not a platform CSRF exemption');
$assert(!Csrf::isExemptPath('/users/new'), 'users not exempt');
$assert(!Csrf::isExemptPath('/audio/llm-studies/work'), 'llm work path not csrf-exempt');

Auth::startSession();
Csrf::rotate();
$t = Csrf::token();
$assert(strlen($t) === 64, 'token length');
$_POST['csrf'] = $t;
$assert(Csrf::verify(), 'verify post field');
$_POST['csrf'] = 'deadbeef';
$assert(!Csrf::verify(), 'reject bad token');
unset($_POST['csrf']);
$_SERVER['HTTP_X_CSRF_TOKEN'] = $t;
$assert(Csrf::verify(), 'verify header');
unset($_SERVER['HTTP_X_CSRF_TOKEN']);

// Mid-POST Auth::check(false) must not rotate CSRF (Router calls can() before verify).
// No DB user: skip guard by leaving user_id empty — only assert rotate() is explicit.
$tStable = Csrf::token();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION['_regen_at'] = time() - 2000;
$_SESSION['user_id'] = 0;
$assert(!Auth::check(false), 'empty session check fails');
$assert(Csrf::token() === $tStable, 'failed check does not rotate csrf');
unset($_SERVER['REQUEST_METHOD']);
$_SESSION['_regen_at'] = time();

// JSON body csrf (shared hosts may strip X-CSRF-Token).
$_SERVER['CONTENT_TYPE'] = 'application/json';
$GLOBALS['FREESAAS_TEST_RAW_BODY'] = json_encode(['csrf' => $t, 'message' => 'hi'], JSON_UNESCAPED_UNICODE);
$assert(Csrf::verify(), 'verify json body csrf');
$GLOBALS['FREESAAS_TEST_RAW_BODY'] = json_encode(['csrf' => 'deadbeef'], JSON_UNESCAPED_UNICODE);
$assert(!Csrf::verify(), 'reject bad json body csrf');
unset($_SERVER['CONTENT_TYPE'], $GLOBALS['FREESAAS_TEST_RAW_BODY']);

$html = '<form method="post" action="/x"><input name="a" value="1"></form>'
    . '<form method="get" action="/y"><input name="b"></form>';
$inj = Csrf::injectForms($html);
$assert(substr_count($inj, 'name="csrf"') === 1, 'inject only POST forms');
$assert(preg_match('/<form method="get"[^>]*>\s*<input name="b"/', $inj) === 1, 'GET form untouched');

// Long lists (e.g. 600 ledger moves in a bulk form) must not exceed pcre.backtrack_limit.
$bigBody = str_repeat('<tr><td>row</td><td>1 000,00</td></tr>', 60000);
$bigHtml = '<form method="post" id="bulk">' . $bigBody . '</form>'
    . '<form id="recon" method="post" hidden><input name="recon_action" value="save"></form>';
$bigInj = Csrf::injectForms($bigHtml);
$assert(substr_count($bigInj, 'name="csrf"') === 2, 'inject into forms after >1MB form body');
$already = '<form method="post"><input type="hidden" name="csrf" value="x"></form>';
$assert(substr_count(Csrf::injectForms($already), 'name="csrf"') === 1, 'no double inject');

$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
$assert(!Csrf::isSameSiteRequest(), 'cross-site denied');
$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
$assert(Csrf::isSameSiteRequest(), 'same-origin ok');
unset($_SERVER['HTTP_SEC_FETCH_SITE']);
$_SERVER['HTTP_HOST'] = 'app.example';
$_SERVER['HTTP_ORIGIN'] = 'https://evil.example';
$assert(!Csrf::isSameSiteRequest(), 'evil origin denied');
$_SERVER['HTTP_ORIGIN'] = 'https://app.example';
$assert(Csrf::isSameSiteRequest(), 'good origin ok');

$routes = ModuleManager::routes();
$db = $routes['/db'] ?? null;
$assert(is_array($db) && empty($db['public']), '/db not public');
$logout = $routes['/logout'] ?? null;
$assert(is_array($logout) && ($logout['methods'] ?? []) === ['POST'], 'logout POST-only');

$jobsLoad = $routes['/terminals/jobs/load'] ?? null;
$jobsTickets = $routes['/terminals/jobs/tickets'] ?? null;
if (is_array($jobsLoad)) {
    $assert(($jobsLoad['methods'] ?? []) === ['POST'], 'terminals jobs/load POST-only');
}
if (is_array($jobsTickets)) {
    $assert(($jobsTickets['methods'] ?? []) === ['POST'], 'terminals jobs/tickets POST-only');
}
$tFloor = $routes['/t'] ?? null;
if (is_array($tFloor)) {
    $assert(!Csrf::isExemptPath('/t'), '/t not csrf-exempt');
    $assert(($tFloor['csrf'] ?? true) === false, '/t opts out of CSRF on the route');
    $methods = $tFloor['methods'] ?? [];
    $assert(in_array('GET', $methods, true) && in_array('POST', $methods, true), '/t allows GET+POST');
}

// Public mutating routes: machine endpoints set csrf=>false; browser forms keep CSRF.
$uiCsrf = [
    '/login' => true,
    '/locale' => true,
    '/oauth/authorize' => true,
    '/cabinet' => true,
    '/cabinet/login' => true,
    '/cabinet/logout' => true,
    '/cabinet/reset' => true,
    '/cabinet/{section}' => true,
    '/shop' => true,
    '/shop/{id}' => true,
    '/shop/c/{id}' => true,
    '/cart' => true,
    '/cart/checkout' => true,
    '/configurator/request' => true,
    '/configurator/d/{token}' => true,
    '/q/{code}' => true,
    '/qr2.php' => true,
    '/bi/s/{token}' => true,
    '/acquiring/checkout' => true,
    '/certificates/cart/apply' => true,
    '/certificates/cart/reset' => true,
    '/documents/qr/{hash}' => true,
    '/documents/s/{token}' => true,
];
$unsafe = ['POST' => true, 'PUT' => true, 'PATCH' => true, 'DELETE' => true];
foreach ($routes as $path => $route) {
    if (!is_array($route) || empty($route['public'])) {
        continue;
    }
    $methods = array_map('strtoupper', $route['methods'] ?? ['GET']);
    $mutates = false;
    foreach ($methods as $m) {
        if (isset($unsafe[$m])) {
            $mutates = true;
            break;
        }
    }
    if (!$mutates) {
        continue;
    }
    $csrfOff = array_key_exists('csrf', $route) && $route['csrf'] === false;
    if ($csrfOff || Csrf::isExemptPath((string)$path) || isset($uiCsrf[$path])) {
        continue;
    }
    $assert(false, $path . ' public mutating route needs csrf=>false or UI CSRF allow-list');
}
if (class_exists('TerminalFormGuard', false)) {
    $ft = TerminalFormGuard::token('T1', 'B1', 'scan');
    $assert(TerminalFormGuard::verify($ft, 'T1', 'B1', 'scan'), '/t form token ok');
    $assert(!TerminalFormGuard::verify($ft, 'T1', 'B2', 'scan'), '/t form token bound to bracelet');
    $assert(!TerminalFormGuard::verify($ft, 'T1', 'B1', ''), '/t form token needs scan token');
    $stale = TerminalFormGuard::token('T1', 'B1', 'scan', time() - 2 * 86400);
    $assert(!TerminalFormGuard::verify($stale, 'T1', 'B1', 'scan'), '/t form token expires');
}

// audio_llm may be disabled in config.example.ini — prefer runtime route, else manifest agent.ops.
$work = $routes['/audio/llm-studies/work'] ?? null;
if (is_array($work)) {
    $assert(($work['methods'] ?? []) === ['POST'], 'llm work POST-only (runtime)');
} elseif (!ModuleManager::isEnabled('audio_llm')) {
    $manifestPath = base_path('modules/audio_llm/module.json');
    $opsMethod = null;
    if (is_file($manifestPath)) {
        $meta = json_decode((string)file_get_contents($manifestPath), true);
        foreach (($meta['agent']['ops'] ?? []) as $op) {
            if (!is_array($op)) {
                continue;
            }
            if (($op['path'] ?? '') === '/audio/llm-studies/work' || ($op['id'] ?? '') === 'audio_llm.studies.work') {
                $opsMethod = strtoupper((string)($op['method'] ?? ''));
                break;
            }
        }
    }
    if ($opsMethod !== null) {
        $assert($opsMethod === 'POST', 'llm work POST-only (manifest agent.ops; module disabled)');
    } else {
        $skip('llm work POST-only (audio_llm disabled, no agent.ops entry)');
    }
} else {
    $assert(false, 'llm work route missing while audio_llm enabled');
}

exit($failed > 0 ? 1 : 0);
