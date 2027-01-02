<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/adenta/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'adenta ping'],
    '/adenta/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'adenta import refs'],
    '/adenta/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'adenta import clients'],
    '/adenta/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'adenta import schedule'],
    '/adenta/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'adenta import workweeks'],
    '/adenta/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'adenta import payments'],
    '/adenta/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'adenta outbox flush'],
    '/adenta/hook' => ["methods" => ['GET', 'POST'], "why" => 'Adenta web-script hook'],
];
