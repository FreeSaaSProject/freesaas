<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/funds/status' => ["methods" => ['GET'], "why" => 'agent_token funds status'],
    '/agent/funds/tree' => ["methods" => ['GET'], "why" => 'agent_token funds tree'],
    '/agent/funds/rules' => ["methods" => ['GET', 'POST'], "why" => 'agent_token funds accrual rules'],
    '/agent/funds/rules/toggle' => ["methods" => ['POST'], "why" => 'agent_token funds rule toggle'],
    '/agent/funds/rules/delete' => ["methods" => ['POST'], "why" => 'agent_token funds rule delete'],
    '/agent/funds/accrue' => ["methods" => ['POST'], "why" => 'agent_token funds accrual run'],
    '/agent/funds/backfill' => ["methods" => ['POST'], "why" => 'agent_token funds expense backfill'],
    '/agent/funds/type-map' => ["methods" => ['GET', 'POST'], "why" => 'agent_token funds type map'],
    '/agent/funds/type-map/delete' => ["methods" => ['POST'], "why" => 'agent_token funds type map delete'],
    '/agent/funds/statement' => ["methods" => ['GET'], "why" => 'agent_token funds statement'],
    '/agent/funds/transfer' => ["methods" => ['GET', 'POST'], "why" => 'agent_token funds transfer'],
    '/agent/funds/movements' => ["methods" => ['GET'], "why" => 'agent_token funds movements'],
    '/agent/funds/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token funds settings (overdraft_mode)'],
];
