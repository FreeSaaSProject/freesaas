<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/backups/replica/tick' => ["methods" => ['POST'], "why" => 'replica pull job tick_token after base_* wipe'],
    '/agent/backups/check' => ["methods" => ['GET'], "why" => 'agent_token backups host readiness'],
    '/agent/backups/cdc' => ["methods" => ['GET'], "why" => 'agent_token backups CDC status'],
    '/agent/backups/cdc/install' => ["methods" => ['POST'], "why" => 'agent_token backups CDC install'],
    '/agent/backups/cdc/uninstall' => ["methods" => ['POST'], "why" => 'agent_token backups CDC uninstall'],
    '/agent/backups/standby' => ["methods" => ['GET'], "why" => 'agent_token backups standby status'],
    '/agent/backups/standby/sync' => ["methods" => ['POST'], "why" => 'agent_token backups standby sync'],
];
