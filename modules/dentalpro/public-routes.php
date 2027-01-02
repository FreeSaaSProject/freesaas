<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/dentalpro/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'dentalpro ping'],
    '/dentalpro/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'dentalpro import refs'],
    '/dentalpro/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'dentalpro import clients'],
    '/dentalpro/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'dentalpro import schedule'],
    '/dentalpro/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'dentalpro import workweeks'],
    '/dentalpro/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'dentalpro import payments'],
    '/dentalpro/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'dentalpro outbox flush'],
];
