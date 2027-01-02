<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/dentistplus/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'dentistplus ping'],
    '/dentistplus/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'dentistplus import refs'],
    '/dentistplus/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'dentistplus import clients'],
    '/dentistplus/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'dentistplus import schedule'],
    '/dentistplus/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'dentistplus import workweeks'],
    '/dentistplus/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'dentistplus import payments'],
    '/dentistplus/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'dentistplus outbox flush'],
];
