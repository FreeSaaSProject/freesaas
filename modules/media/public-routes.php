<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/media/o/{id}/{token}' => ["methods" => ['GET'], "why" => 'public route of media'],
    '/agent/media/owners' => ["methods" => ['GET'], "why" => 'agent_token media owners catalog'],
    '/agent/media/for-owner' => ["methods" => ['GET'], "why" => 'agent_token media list for owner'],
    '/agent/media/upload' => ["methods" => ['POST'], "why" => 'agent_token media image upload'],
    '/agent/media/meta' => ["methods" => ['POST'], "why" => 'agent_token media attachment meta patch'],
];
