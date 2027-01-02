<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/sqns/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'sqns ping'],
    '/sqns/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'sqns import refs'],
    '/sqns/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'sqns import clients'],
    '/sqns/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'sqns import schedule'],
    '/sqns/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'sqns import workweeks'],
    '/sqns/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'sqns import payments'],
    '/sqns/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'sqns outbox flush'],
    '/sqns/webhook' => ["methods" => ['POST', 'GET'], "why" => 'sqns inbound webhook'],
];
