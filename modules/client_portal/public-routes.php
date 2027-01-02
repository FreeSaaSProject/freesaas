<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/cabinet/login' => ["methods" => ['GET', 'POST'], "why" => 'client portal login'],
    '/cabinet/logout' => ["methods" => ['GET', 'POST'], "why" => 'client portal logout'],
    '/cabinet/forgot' => ["methods" => ['GET'], "why" => 'client portal password forgot (open bots)'],
    '/cabinet/reset' => ["methods" => ['GET', 'POST'], "why" => 'client portal password reset'],
    '/cabinet' => ["methods" => ['GET', 'POST'], "why" => 'client portal home'],
    '/cabinet/{section}' => ["methods" => ['GET', 'POST'], "why" => 'client portal section'],
    '/agent/client-portal/diagnose' => ["methods" => ['GET'], "why" => 'agent_token client portal diagnose'],
    '/agent/client-portal/password-reset' => ["methods" => ['POST'], "why" => 'agent_token client portal password reset'],
];
