<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/infodent/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'infodent ping'],
    '/infodent/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'infodent import refs'],
    '/infodent/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'infodent import clients'],
    '/infodent/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'infodent import schedule'],
    '/infodent/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'infodent import workweeks'],
    '/infodent/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'infodent import payments'],
    '/infodent/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'infodent outbox flush'],
];
