<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/amocrm/jobs/import' => ["methods" => ['GET', 'POST'], "why" => 'public route of amocrm'],
    '/amocrm/jobs/outbox' => ["methods" => ['GET', 'POST'], "why" => 'public route of amocrm'],
    '/amocrm/jobs/ping' => ["methods" => ['GET', 'POST'], "why" => 'public route of amocrm'],
    '/amocrm/webhook' => ["methods" => ['GET', 'POST'], "why" => 'public route of amocrm'],
];
