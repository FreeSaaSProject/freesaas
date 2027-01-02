<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/acquiring/checkout' => ["methods" => ['GET', 'POST'], "why" => 'public route of acquiring'],
    '/acquiring/webhook/{provider}' => ["methods" => ['POST'], "why" => 'public route of acquiring'],
];
