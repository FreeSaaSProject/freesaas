<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/gcal/oauth' => ["methods" => ['GET'], "why" => 'public route of gcal'],
    '/agent/gcal/status' => ["methods" => ['GET'], "why" => 'agent_token gcal status'],
    '/agent/gcal/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token gcal settings'],
    '/agent/gcal/queue/drain' => ["methods" => ['POST'], "why" => 'agent_token gcal drain'],
];
