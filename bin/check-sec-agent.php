#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Security regressions for the HTTP /agent/* token gate:
 * - repeated failed attempts from one IP are throttled (HTTP 429) inside a window;
 * - the window expires; other IPs are unaffected;
 * - every gate that compares a token records failures (static wiring check).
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

$ip = '203.0.113.' . random_int(1, 254) . '-sec-test';
$other = '198.51.100.' . random_int(1, 254) . '-sec-test';
$t0 = 1_700_000_000;
AgentAuth::clearThrottle($ip);
AgentAuth::clearThrottle($other);

try {
    $assert(!AgentAuth::isThrottled($ip, $t0), 'clean IP is not throttled');
    for ($i = 0; $i < AgentAuth::THROTTLE_MAX - 1; $i++) {
        AgentAuth::noteFailure($ip, $t0 + $i);
    }
    $assert(!AgentAuth::isThrottled($ip, $t0 + 30), 'below max failures: not throttled');
    AgentAuth::noteFailure($ip, $t0 + 31);
    $assert(AgentAuth::isThrottled($ip, $t0 + 32), 'at max failures: throttled');
    $assert(!AgentAuth::isThrottled($other, $t0 + 32), 'other IP unaffected');
    $assert(!AgentAuth::isThrottled($ip, $t0 + AgentAuth::THROTTLE_WINDOW + 100), 'throttle expires after the window');

    // Window restarts after expiry (old failures must not count).
    AgentAuth::noteFailure($ip, $t0 + AgentAuth::THROTTLE_WINDOW + 200);
    $assert(!AgentAuth::isThrottled($ip, $t0 + AgentAuth::THROTTLE_WINDOW + 201), 'counter restarts after expiry');
} finally {
    AgentAuth::clearThrottle($ip);
    AgentAuth::clearThrottle($other);
}

$src = (string)file_get_contents(dirname(__DIR__) . '/app/AgentAuth.php');
foreach (['assertToken', 'assertCronToken', 'assertDumpFileAccess'] as $fn) {
    $ok = (bool)preg_match('/function ' . $fn . '\(.*?\n    \}\n/s', $src, $m)
        && str_contains($m[0], 'denyIfThrottled()')
        && str_contains($m[0], 'failAttempt()');
    $assert($ok, "{$fn}: throttle check + failure recording wired");
}

exit($failed > 0 ? 1 : 0);
