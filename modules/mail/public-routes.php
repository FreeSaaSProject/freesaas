<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/agent/mail/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token mail settings'],
    '/agent/mail/test' => ["methods" => ['POST'], "why" => 'agent_token mail test send'],
    '/agent/mail/sends' => ["methods" => ['GET'], "why" => 'agent_token mail queue list'],
    '/agent/mail/mx' => ["methods" => ['GET'], "why" => 'agent_token mail mail mx'],
    '/agent/mail/pilot-repair' => ["methods" => ['POST'], "why" => 'agent_token mail mail pilot-repair'],
];
