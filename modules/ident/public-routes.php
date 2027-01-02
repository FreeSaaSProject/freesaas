<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/ident/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'ident ping'],
    '/ident/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'ident import refs'],
    '/ident/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'ident import clients'],
    '/ident/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'ident import schedule'],
    '/ident/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'ident import workweeks'],
    '/ident/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'ident import payments'],
    '/ident/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'ident outbox flush'],
    '/ident/GetTickets' => ["methods" => ['GET'], "why" => 'IDENT GetTickets'],
    '/ident/GetFinishedCalls' => ["methods" => ['GET'], "why" => 'IDENT GetFinishedCalls'],
    '/ident/GetOngoingCalls' => ["methods" => ['GET'], "why" => 'IDENT GetOngoingCalls'],
    '/ident/PostTimeTable' => ["methods" => ['POST'], "why" => 'IDENT PostTimeTable'],
];
