<?php
declare(strict_types=1);

/**
 * Public route allow-list for this module.
 * Merged by bin/check-routes.php with the platform list in bin/public-routes.php.
 *
 * @return array<string, array{methods: list<string>, why: string}>
 */
return [
    '/bi/s/{token}' => ["methods" => ['GET', 'POST'], "why" => 'BI report family share link (guest or staff)'],
    '/agent/bi/legend' => ["methods" => ['GET'], "why" => 'agent_token BI legend'],
    '/agent/bi/families' => ["methods" => ['GET'], "why" => 'agent_token BI families list'],
    '/agent/bi/family' => ["methods" => ['GET'], "why" => 'agent_token BI family get'],
    '/agent/bi/family/validate' => ["methods" => ['POST'], "why" => 'agent_token BI family validate'],
    '/agent/bi/family/save' => ["methods" => ['POST'], "why" => 'agent_token BI family save'],
    '/agent/bi/family/delete' => ["methods" => ['POST'], "why" => 'agent_token BI family delete'],
    '/agent/bi/run' => ["methods" => ['POST'], "why" => 'agent_token BI report run'],
];
