<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/budget/status' => ["methods" => ['GET'], "why" => 'agent_token budget status'],
    '/agent/budget/articles' => ["methods" => ['GET', 'POST'], "why" => 'agent_token budget articles'],
    '/agent/budget/articles/delete' => ["methods" => ['POST'], "why" => 'agent_token budget article delete'],
    '/agent/budget/be' => ["methods" => ['GET'], "why" => 'agent_token budget break-even'],
    '/agent/budget/plan' => ["methods" => ['GET', 'POST'], "why" => 'agent_token budget month plan'],
    '/agent/budget/history' => ["methods" => ['GET'], "why" => 'agent_token budget plan-fact history'],
    '/agent/budget/analytics' => ["methods" => ['GET'], "why" => 'agent_token budget analytics'],
    '/agent/budget/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token budget settings'],
    '/agent/budget/income' => ["methods" => ['GET', 'POST'], "why" => 'agent_token budget income plan'],
];
