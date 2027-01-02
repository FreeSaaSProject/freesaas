<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/medods/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'medods ping'],
    '/medods/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'medods import refs'],
    '/medods/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'medods import clients'],
    '/medods/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'medods import schedule'],
    '/medods/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'medods import workweeks'],
    '/medods/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'medods import payments'],
    '/medods/jobs/import-clinical' => ["methods" => ['POST', 'GET'], "why" => 'medods import clinical'],
    '/medods/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'medods outbox flush'],
];
