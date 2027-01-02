<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/sms/status' => ["methods" => ['GET'], "why" => 'agent_token sms health'],
    '/agent/sms/sends' => ["methods" => ['GET'], "why" => 'agent_token sms queue'],
    '/agent/sms/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token sms settings'],
];
