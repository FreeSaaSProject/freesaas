<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/archimed/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'archimed ping'],
    '/archimed/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'archimed import refs'],
    '/archimed/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'archimed import clients'],
    '/archimed/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'archimed import schedule'],
    '/archimed/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'archimed import workweeks'],
    '/archimed/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'archimed import payments'],
    '/archimed/jobs/import-clinical' => ["methods" => ['POST', 'GET'], "why" => 'archimed import clinical'],
    '/archimed/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'archimed outbox flush'],
];
