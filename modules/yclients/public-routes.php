<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/yclients/jobs/import-clients' => ["methods" => ['GET', 'POST'], "why" => 'public route of yclients'],
    '/yclients/jobs/ping' => ["methods" => ['GET', 'POST'], "why" => 'public route of yclients'],
];
