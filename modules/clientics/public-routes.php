<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/clientics/jobs/import-appointments' => ["methods" => ['GET', 'POST'], "why" => 'public route of clientics'],
    '/clientics/jobs/import-clients' => ["methods" => ['GET', 'POST'], "why" => 'public route of clientics'],
    '/clientics/jobs/import-refs' => ["methods" => ['GET', 'POST'], "why" => 'public route of clientics'],
    '/clientics/jobs/inventory' => ["methods" => ['GET', 'POST'], "why" => 'public route of clientics'],
    '/clientics/jobs/outbox' => ["methods" => ['GET', 'POST'], "why" => 'public route of clientics'],
    '/clientics/jobs/ping' => ["methods" => ['GET', 'POST'], "why" => 'public route of clientics'],
    '/clientics/webhook' => ["methods" => ['GET', 'POST'], "why" => 'public route of clientics'],
];
