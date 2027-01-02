<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/banks/jobs/sync' => ["methods" => ['POST', 'GET'], "why" => 'banks sync worker'],
    '/agent/banks/status' => ["methods" => ['GET'], "why" => 'agent_token banks status'],
    '/agent/banks/settings' => ["methods" => ['GET', 'POST'], "why" => 'agent_token banks settings'],
    '/agent/banks/certs' => ["methods" => ['POST'], "why" => 'agent_token banks mTLS upload'],
    '/agent/banks/probe' => ["methods" => ['POST'], "why" => 'agent_token banks OAuth probe'],
    '/agent/banks/csr' => ["methods" => ['GET', 'POST'], "why" => 'agent_token banks Alfa CSR'],
    '/agent/banks/setup' => ["methods" => ['GET', 'POST'], "why" => 'agent_token banks setup wizard'],
    '/agent/banks/integrations' => ["methods" => ['GET', 'POST'], "why" => 'agent_token banks integrations'],
    '/agent/banks/integrations/connect' => ["methods" => ['POST'], "why" => 'agent_token banks integration connect'],
    '/agent/banks/integrations/probe-scopes' => ["methods" => ['POST'], "why" => 'agent_token banks scope probe'],
];
