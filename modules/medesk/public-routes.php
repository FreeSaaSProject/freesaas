<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/medesk/jobs/ping' => ["methods" => ['POST', 'GET'], "why" => 'medesk ping'],
    '/medesk/jobs/import-refs' => ["methods" => ['POST', 'GET'], "why" => 'medesk import refs'],
    '/medesk/jobs/import-clients' => ["methods" => ['POST', 'GET'], "why" => 'medesk import clients'],
    '/medesk/jobs/import-schedule' => ["methods" => ['POST', 'GET'], "why" => 'medesk import schedule'],
    '/medesk/jobs/import-workweeks' => ["methods" => ['POST', 'GET'], "why" => 'medesk import workweeks'],
    '/medesk/jobs/import-payments' => ["methods" => ['POST', 'GET'], "why" => 'medesk import payments'],
    '/medesk/jobs/outbox' => ["methods" => ['POST', 'GET'], "why" => 'medesk outbox flush'],
];
