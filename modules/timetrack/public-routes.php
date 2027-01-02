<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/timetrack/ingest' => ["methods" => ['POST'], "why" => 'timetrack device-token (fstt_*) batch ingest'],
    '/agent/timetrack/status' => ["methods" => ['GET'], "why" => 'timetrack device-token (fstt_*) status probe'],
    '/agent/timetrack/devices' => ["methods" => ['GET', 'POST'], "why" => 'agent_token timetrack device provisioning'],
];
