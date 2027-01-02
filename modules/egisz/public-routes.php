<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/egisz/worker/claim' => ["methods" => ['GET', 'POST'], "why" => 'public route of egisz'],
    '/egisz/worker/hello' => ["methods" => ['GET', 'POST'], "why" => 'public route of egisz'],
    '/egisz/worker/result' => ["methods" => ['GET', 'POST'], "why" => 'public route of egisz'],
];
