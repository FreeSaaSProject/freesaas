#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Session-authenticated routes must not opt out of the central CSRF check
 * ('csrf' => false) unless they are allow-listed AND verify the token themselves.
 * Public machine endpoints (own auth: bearer/secret/webhook) are covered by check-routes.php.
 *
 * Enable all modules before running (CI does) so every route is registered.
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

/** path => page file that calls Csrf::verify() itself. */
$allowed = [
    '/import/jobs/tabular' => 'modules/import/pages/jobs_tabular.php',
    '/import/jobs/rollback' => 'modules/import/pages/jobs_rollback.php',
    '/import/jobs/exit' => 'modules/import/pages/jobs_exit.php',
];

$seen = 0;
foreach (ModuleManager::routes() as $path => $route) {
    if (!is_array($route) || ($route['csrf'] ?? true) !== false || !empty($route['public'])) {
        continue;
    }
    $seen++;
    if (!isset($allowed[$path])) {
        $assert(false, "session route opts out of CSRF without allow-list entry: {$path}");
        continue;
    }
    $src = (string)@file_get_contents(dirname(__DIR__) . '/' . $allowed[$path]);
    $assert(
        str_contains($src, 'Csrf::verify('),
        "csrf=>false route {$path} verifies the token itself"
    );
}
$assert(true, "checked {$seen} session route(s) with csrf=>false");

exit($failed > 0 ? 1 : 0);
