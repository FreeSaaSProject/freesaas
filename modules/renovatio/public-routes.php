<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/renovatio/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'renovatio ping'],
    '/renovatio/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'renovatio import refs'],
    '/renovatio/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'renovatio import clients'],
    '/renovatio/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'renovatio import schedule'],
    '/renovatio/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'renovatio import workweeks'],
    '/renovatio/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'renovatio import payments'],
    '/renovatio/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'renovatio outbox flush'],
];
