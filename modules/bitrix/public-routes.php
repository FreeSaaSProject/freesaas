<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/bitrix/jobs/import' => ["methods" => ['GET', 'POST'], "why" => 'public route of bitrix'],
    '/bitrix/jobs/outbox' => ["methods" => ['GET', 'POST'], "why" => 'public route of bitrix'],
    '/bitrix/jobs/ping' => ["methods" => ['GET', 'POST'], "why" => 'public route of bitrix'],
    '/bitrix/webhook' => ["methods" => ['GET', 'POST'], "why" => 'public route of bitrix'],
];
